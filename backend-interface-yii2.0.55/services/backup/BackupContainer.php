<?php

declare(strict_types=1);

namespace app\services\backup;

use RuntimeException;

/**
 * Envelope-encrypted offline backup container.
 *
 * File layout:
 *   "LSFBAK1\n" | 4-byte header length | header JSON | chunk records
 *
 * Header JSON is used verbatim as AEAD associated data for every payload
 * chunk, so tampering with the header breaks decryption. Each payload chunk is
 * AES-256-GCM encrypted with a per-container random 32-byte DEK and a nonce
 * built from a 4-byte random prefix plus an 8-byte chunk counter.
 *
 * The DEK is wrapped to one or more recipients:
 *   - local-dpapi: DPAPI LocalMachine (same machine only);
 *   - argon2id: 32-byte KEK from the recovery passphrase.
 *
 * The recovery KDF stores a 16-byte salt and fixed parameters. libsodium's
 * Argon2id13 API exposes memory/time but not parallelism; the recorded
 * parallelism is 1 and the KDF is otherwise v=19, m=65536 KiB, t=3.
 */
final class BackupContainer
{
    public const MAGIC = "LSFBAK1\n";
    public const FORMAT = 'lsf-offline-backup';
    public const VERSION = 1;
    public const CHUNK_SIZE = 1048576;
    public const KEY_BYTES = 32;
    public const NONCE_BYTES = 12;
    public const TAG_BYTES = 16;

    /** @return array{header:array,headerBytes:string,bodyOffset:int} */
    public static function open(string $containerPath): array
    {
        $fh = @fopen($containerPath, 'rb');
        if (!is_resource($fh)) throw new RuntimeException('cannot open backup container');
        try {
            $magic = fread($fh, strlen(self::MAGIC));
            if ($magic !== self::MAGIC) throw new RuntimeException('backup container magic is invalid');
            $lengthRaw = fread($fh, 4);
            if (!is_string($lengthRaw) || strlen($lengthRaw) !== 4) {
                throw new RuntimeException('backup header length is truncated');
            }
            $length = (int)unpack('Nlength', $lengthRaw)['length'];
            if ($length < 2 || $length > 1048576) throw new RuntimeException('backup header length is invalid');
            $headerBytes = fread($fh, $length);
            if (!is_string($headerBytes) || strlen($headerBytes) !== $length) {
                throw new RuntimeException('backup header is truncated');
            }
            $header = json_decode($headerBytes, true);
            if (!is_array($header)
                || ($header['format'] ?? '') !== self::FORMAT
                || (int)($header['version'] ?? 0) !== self::VERSION
                || !is_array($header['payload'] ?? null)
                || !is_array($header['recipients'] ?? null)) {
                throw new RuntimeException('backup header is invalid');
            }
            $payload = $header['payload'];
            foreach (['cipher', 'chunkSize', 'chunkCount', 'plainSize', 'sha256', 'noncePrefix'] as $field) {
                if (!array_key_exists($field, $payload)) throw new RuntimeException("backup payload is missing {$field}");
            }
            if (($payload['cipher'] ?? '') !== 'aes-256-gcm-chunked'
                || (int)$payload['chunkSize'] !== self::CHUNK_SIZE
                || (int)$payload['chunkCount'] < 0
                || (int)$payload['plainSize'] < 0
                || preg_match('/^[a-f0-9]{64}$/D', (string)$payload['sha256']) !== 1) {
                throw new RuntimeException('backup payload metadata is invalid');
            }
            $prefix = base64_decode((string)$payload['noncePrefix'], true);
            if ($prefix === false || strlen($prefix) !== 4) throw new RuntimeException('backup nonce prefix is invalid');
            $bodyOffset = strlen(self::MAGIC) + 4 + $length;
            return ['header' => $header, 'headerBytes' => $headerBytes, 'bodyOffset' => $bodyOffset];
        } finally {
            fclose($fh);
        }
    }

    /**
     * Encrypt a tar file into a container. The output is written to a temp file
     * and atomically renamed, so a crash never leaves a half container under the
     * final name.
     *
     * @param array<string,mixed> $metadata
     * @param list<array<string,mixed>> $recipients
     * @return array{header:array,containerSize:int}
     */
    public static function create(
        string $plainPath,
        string $containerPath,
        array $metadata,
        string $dek,
        array $recipients
    ): array {
        if (strlen($dek) !== self::KEY_BYTES) throw new RuntimeException('backup DEK must be 32 bytes');
        if (!is_file($plainPath)) throw new RuntimeException('backup payload tar is missing');
        if ($recipients === []) throw new RuntimeException('backup needs at least one recipient');
        self::assertAesGcm();

        $plainSize = filesize($plainPath);
        $sha256 = hash_file('sha256', $plainPath);
        if ($plainSize === false || !is_string($sha256)) throw new RuntimeException('cannot hash backup payload');
        $chunkCount = (int)ceil($plainSize / self::CHUNK_SIZE);
        $noncePrefix = random_bytes(4);
        $header = array_merge($metadata, [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'payload' => [
                'cipher' => 'aes-256-gcm-chunked',
                'chunkSize' => self::CHUNK_SIZE,
                'chunkCount' => $chunkCount,
                'plainSize' => $plainSize,
                'sha256' => $sha256,
                'noncePrefix' => base64_encode($noncePrefix),
            ],
            'recipients' => $recipients,
        ]);
        $headerBytes = json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($headerBytes) > 1048576) throw new RuntimeException('backup header is too large');

        $tmp = $containerPath . '.tmp-' . bin2hex(random_bytes(6));
        $in = @fopen($plainPath, 'rb');
        $out = @fopen($tmp, 'wb');
        if (!is_resource($in) || !is_resource($out)) {
            if (is_resource($in)) fclose($in);
            if (is_resource($out)) fclose($out);
            @unlink($tmp);
            throw new RuntimeException('cannot open backup input/output');
        }
        try {
            self::writeAll($out, self::MAGIC . pack('N', strlen($headerBytes)) . $headerBytes);
            $index = 0;
            $remaining = $plainSize;
            while ($remaining > 0) {
                $want = min(self::CHUNK_SIZE, $remaining);
                $chunk = self::readExact($in, $want);
                if (!is_string($chunk) || strlen($chunk) !== $want) {
                    throw new RuntimeException('backup payload changed while reading');
                }
                $nonce = self::chunkNonce($noncePrefix, $index);
                $cipher = sodium_crypto_aead_aes256gcm_encrypt($chunk, $headerBytes, $nonce, $dek);
                if (!is_string($cipher) || strlen($cipher) !== $want + self::TAG_BYTES) {
                    throw new RuntimeException('backup chunk encryption failed');
                }
                self::writeAll($out, pack('N', strlen($cipher)) . $cipher);
                $remaining -= $want;
                $index++;
            }
            if (fread($in, 1) !== '' && !feof($in)) {
                throw new RuntimeException('backup payload grew while reading');
            }
            if (!fflush($out)) throw new RuntimeException('cannot flush backup container');
        } catch (\Throwable $e) {
            fclose($in);
            fclose($out);
            @unlink($tmp);
            throw $e;
        }
        fclose($in);
        fclose($out);
        if (!@rename($tmp, $containerPath)) {
            @unlink($tmp);
            throw new RuntimeException('cannot install backup container atomically');
        }
        return [
            'header' => $header,
            'containerSize' => (int)filesize($containerPath),
        ];
    }

    /** @return array{size:int,sha256:string} */
    public static function decryptToFile(string $containerPath, string $dek, string $outPath): array
    {
        if (strlen($dek) !== self::KEY_BYTES) throw new RuntimeException('backup DEK must be 32 bytes');
        self::assertAesGcm();
        $opened = self::open($containerPath);
        $header = $opened['header'];
        $payload = $header['payload'];
        $prefix = base64_decode((string)$payload['noncePrefix'], true);
        if ($prefix === false || strlen($prefix) !== 4) throw new RuntimeException('backup nonce prefix is invalid');
        $chunkSize = (int)$payload['chunkSize'];
        $chunkCount = (int)$payload['chunkCount'];
        $plainSize = (int)$payload['plainSize'];

        $fh = @fopen($containerPath, 'rb');
        $out = @fopen($outPath, 'wb');
        if (!is_resource($fh) || !is_resource($out)) {
            if (is_resource($fh)) fclose($fh);
            if (is_resource($out)) fclose($out);
            @unlink($outPath);
            throw new RuntimeException('cannot open backup container/output');
        }
        try {
            if (fseek($fh, $opened['bodyOffset']) !== 0) throw new RuntimeException('cannot seek backup body');
            $ctx = hash_init('sha256');
            $total = 0;
            for ($index = 0; $index < $chunkCount; $index++) {
                $lengthRaw = fread($fh, 4);
                if (!is_string($lengthRaw) || strlen($lengthRaw) !== 4) {
                    throw new RuntimeException('backup chunk length is truncated');
                }
                $length = (int)unpack('Nlength', $lengthRaw)['length'];
                $want = min($chunkSize, $plainSize - $total);
                if ($length !== $want + self::TAG_BYTES) {
                    throw new RuntimeException('backup chunk length is invalid');
                }
                $cipher = self::readExact($fh, $length);
                if (!is_string($cipher) || strlen($cipher) !== $length) {
                    throw new RuntimeException('backup chunk is truncated');
                }
                $nonce = self::chunkNonce($prefix, $index);
                $plain = sodium_crypto_aead_aes256gcm_decrypt($cipher, $opened['headerBytes'], $nonce, $dek);
                if (!is_string($plain) || strlen($plain) !== $want) {
                    throw new RuntimeException('backup authentication failed');
                }
                self::writeAll($out, $plain);
                hash_update($ctx, $plain);
                $total += $want;
            }
            $trailing = fread($fh, 1);
            if ($trailing !== '' && $trailing !== false) throw new RuntimeException('backup has trailing bytes');
            if ($total !== $plainSize) throw new RuntimeException('backup plaintext size mismatch');
            $digest = hash_final($ctx);
            if (!hash_equals((string)$payload['sha256'], $digest)) {
                throw new RuntimeException('backup plaintext SHA-256 mismatch');
            }
            if (!fflush($out)) throw new RuntimeException('cannot flush backup plaintext');
        } catch (\Throwable $e) {
            fclose($fh);
            fclose($out);
            @unlink($outPath);
            throw $e;
        }
        fclose($fh);
        fclose($out);
        return ['size' => $total, 'sha256' => $digest];
    }

    /** @param array<string,mixed> $recipient */
    public static function unwrapLocal(array $recipient, string $localKey): string
    {
        if (($recipient['type'] ?? '') !== 'local-dpapi') throw new RuntimeException('recipient is not local-dpapi');
        if (strlen($localKey) !== self::KEY_BYTES) throw new RuntimeException('local backup key length is invalid');
        $nonce = base64_decode((string)($recipient['nonce'] ?? ''), true);
        $wrapped = base64_decode((string)($recipient['wrappedDek'] ?? ''), true);
        if ($nonce === false || strlen($nonce) !== self::NONCE_BYTES || $wrapped === false || $wrapped === '') {
            throw new RuntimeException('local recipient is invalid');
        }
        $dek = sodium_crypto_aead_aes256gcm_decrypt(
            $wrapped,
            self::localAd($recipient),
            $nonce,
            $localKey
        );
        if (!is_string($dek) || strlen($dek) !== self::KEY_BYTES) {
            throw new RuntimeException('local backup key is incorrect');
        }
        return $dek;
    }

    /** @param array<string,mixed> $recipient */
    public static function unwrapPassphrase(array $recipient, string $passphrase): string
    {
        if (($recipient['type'] ?? '') !== 'argon2id') throw new RuntimeException('recipient is not argon2id');
        if (strlen($passphrase) < 12) throw new RuntimeException('recovery passphrase is too short');
        if ((int)($recipient['opslimit'] ?? 0) !== 3
            || (int)($recipient['memlimitKiB'] ?? 0) !== 65536
            || (int)($recipient['parallelism'] ?? 0) !== 1) {
            throw new RuntimeException('recovery KDF parameters are not the supported profile');
        }
        $salt = base64_decode((string)($recipient['salt'] ?? ''), true);
        $nonce = base64_decode((string)($recipient['nonce'] ?? ''), true);
        $wrapped = base64_decode((string)($recipient['wrappedDek'] ?? ''), true);
        if ($salt === false || strlen($salt) !== 16
            || $nonce === false || strlen($nonce) !== self::NONCE_BYTES
            || $wrapped === false || $wrapped === '') {
            throw new RuntimeException('recovery recipient is invalid');
        }
        $kek = self::derivePassphraseKey($passphrase, $salt);
        $dek = sodium_crypto_aead_aes256gcm_decrypt($wrapped, self::passphraseAd($recipient), $nonce, $kek);
        sodium_memzero($kek);
        if (!is_string($dek) || strlen($dek) !== self::KEY_BYTES) {
            throw new RuntimeException('recovery passphrase is incorrect');
        }
        return $dek;
    }

    /** @return array<string,mixed> */
    public static function wrapPassphrase(string $dek, string $passphrase, string $keyId = 'recovery-v1'): array
    {
        if (strlen($dek) !== self::KEY_BYTES) throw new RuntimeException('backup DEK must be 32 bytes');
        if (strlen($passphrase) < 12) throw new RuntimeException('recovery passphrase must be at least 12 characters');
        if (preg_match('/^[A-Za-z0-9._-]{1,40}$/D', $keyId) !== 1) throw new RuntimeException('recovery keyId is invalid');
        self::assertAesGcm();
        $salt = random_bytes(16);
        $nonce = random_bytes(self::NONCE_BYTES);
        $kek = self::derivePassphraseKey($passphrase, $salt);
        $recipient = [
            'type' => 'argon2id',
            'keyId' => $keyId,
            'salt' => base64_encode($salt),
            'opslimit' => 3,
            'memlimitKiB' => 65536,
            'parallelism' => 1,
            'nonce' => base64_encode($nonce),
        ];
        $wrapped = sodium_crypto_aead_aes256gcm_encrypt($dek, self::passphraseAd($recipient), $nonce, $kek);
        sodium_memzero($kek);
        if (!is_string($wrapped)) throw new RuntimeException('cannot wrap backup DEK for passphrase');
        $recipient['wrappedDek'] = base64_encode($wrapped);
        return $recipient;
    }

    /**
     * Seal the DEK to a vendor-signed X25519 recovery recipient.
     *
     * The caller must verify the signed recipient document before calling this
     * method; the document is embedded so restore can verify it again.
     *
     * @param array<string,mixed> $signedDocument
     * @return array<string,mixed>
     */
    public static function wrapVendor(string $dek, array $signedDocument, string $x25519PublicKeyBase64): array
    {
        if (strlen($dek) !== self::KEY_BYTES) throw new RuntimeException('backup DEK must be 32 bytes');
        $payload = $signedDocument['payload'] ?? null;
        if (!is_array($payload) || ($payload['documentType'] ?? '') !== 'recovery-recipient'
            || !is_string($payload['keyId'] ?? null)
            || preg_match('/^[A-Za-z0-9._-]{1,40}$/D', $payload['keyId']) !== 1
            || !is_string($payload['x25519PublicKey'] ?? null)
            || !hash_equals((string)$payload['x25519PublicKey'], $x25519PublicKeyBase64)) {
            throw new RuntimeException('vendor recovery recipient document is invalid');
        }
        $publicKey = base64_decode($x25519PublicKeyBase64, true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new RuntimeException('vendor X25519 public key is invalid');
        }
        $sealed = sodium_crypto_box_seal($dek, $publicKey);
        if (!is_string($sealed) || $sealed === '') throw new RuntimeException('cannot seal DEK to vendor key');
        return [
            'type' => 'vendor-x25519',
            'keyId' => (string)$payload['keyId'],
            'signingKeyId' => (string)($signedDocument['keyId'] ?? ''),
            'x25519PublicKey' => $x25519PublicKeyBase64,
            'sealedDek' => base64_encode($sealed),
            'recipientDocument' => base64_encode(json_encode($signedDocument, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Verify the embedded vendor recipient document and open the sealed DEK.
     *
     * @param array<string,mixed> $recipient
     * @param array<string,string> $vendorPublicKeys keyId => Ed25519 public key
     */
    public static function unwrapVendor(array $recipient, string $secretKeyBase64, array $vendorPublicKeys): string
    {
        if (($recipient['type'] ?? '') !== 'vendor-x25519') throw new RuntimeException('recipient is not vendor-x25519');
        $docJson = base64_decode((string)($recipient['recipientDocument'] ?? ''), true);
        $document = is_string($docJson) ? json_decode($docJson, true) : null;
        if (!is_array($document)) throw new RuntimeException('vendor recipient document is invalid');
        $verifier = new \app\services\license\LicenseVerifier($vendorPublicKeys);
        $verified = $verifier->verify($document);
        $payload = $verified['payload'];
        if (($payload['documentType'] ?? '') !== 'recovery-recipient'
            || (string)($payload['keyId'] ?? '') !== (string)($recipient['keyId'] ?? '')
            || (string)($payload['x25519PublicKey'] ?? '') !== (string)($recipient['x25519PublicKey'] ?? '')
            || (string)($document['keyId'] ?? '') !== (string)($recipient['signingKeyId'] ?? '')) {
            throw new RuntimeException('vendor recipient document does not match the container recipient');
        }
        $publicKey = base64_decode((string)$recipient['x25519PublicKey'], true);
        $secretKey = base64_decode($secretKeyBase64, true);
        $sealed = base64_decode((string)($recipient['sealedDek'] ?? ''), true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES
            || $secretKey === false || strlen($secretKey) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES
            || $sealed === false || $sealed === '') {
            throw new RuntimeException('vendor recovery material is invalid');
        }
        $keypair = $secretKey . $publicKey;
        $dek = sodium_crypto_box_seal_open($sealed, $keypair);
        sodium_memzero($secretKey);
        sodium_memzero($keypair);
        if (!is_string($dek) || strlen($dek) !== self::KEY_BYTES) {
            throw new RuntimeException('vendor recovery key is incorrect');
        }
        return $dek;
    }

    /** @return array<string,mixed> */
    public static function wrapLocal(string $dek, string $localKey, string $keyId = 'local-backup-v1'): array
    {
        if (strlen($dek) !== self::KEY_BYTES) throw new RuntimeException('backup DEK must be 32 bytes');
        if (strlen($localKey) !== self::KEY_BYTES) throw new RuntimeException('local backup key must be 32 bytes');
        if (preg_match('/^[A-Za-z0-9._-]{1,40}$/D', $keyId) !== 1) throw new RuntimeException('local keyId is invalid');
        $nonce = random_bytes(self::NONCE_BYTES);
        $recipient = ['type' => 'local-dpapi', 'keyId' => $keyId, 'nonce' => base64_encode($nonce)];
        $wrapped = sodium_crypto_aead_aes256gcm_encrypt($dek, self::localAd($recipient), $nonce, $localKey);
        if (!is_string($wrapped)) throw new RuntimeException('cannot wrap backup DEK for local key');
        $recipient['wrappedDek'] = base64_encode($wrapped);
        return $recipient;
    }

    /** @param array<string,mixed> $recipient */
    private static function localAd(array $recipient): string
    {
        return 'lsfbak1|local|' . (string)($recipient['keyId'] ?? '');
    }

    private static function derivePassphraseKey(string $passphrase, string $salt): string
    {
        if (!function_exists('sodium_crypto_pwhash')) throw new RuntimeException('sodium_crypto_pwhash is unavailable');
        $key = sodium_crypto_pwhash(
            self::KEY_BYTES,
            $passphrase,
            $salt,
            3,
            65536 * 1024,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        );
        if (!is_string($key) || strlen($key) !== self::KEY_BYTES) {
            throw new RuntimeException('cannot derive recovery key');
        }
        return $key;
    }

    /** @param array<string,mixed> $recipient */
    private static function passphraseAd(array $recipient): string
    {
        return 'lsfbak1|recovery|' . (string)$recipient['keyId']
            . '|' . (string)$recipient['salt']
            . '|' . (int)$recipient['opslimit']
            . '|' . (int)$recipient['memlimitKiB']
            . '|' . (int)$recipient['parallelism'];
    }

    private static function chunkNonce(string $prefix, int $index): string
    {
        return $prefix . pack('N2', 0, $index);
    }

    private static function assertAesGcm(): void
    {
        if (!function_exists('sodium_crypto_aead_aes256gcm_is_available')
            || !sodium_crypto_aead_aes256gcm_is_available()) {
            throw new RuntimeException('AES-256-GCM is unavailable');
        }
    }

    /** @param resource $handle */
    private static function writeAll($handle, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($handle, substr($data, $offset));
            if ($written === false || $written === 0) throw new RuntimeException('backup write failed');
            $offset += $written;
        }
    }

    /** @param resource $handle */
    private static function readExact($handle, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $piece = fread($handle, $length - strlen($data));
            if ($piece === false || $piece === '') break;
            $data .= $piece;
        }
        return $data;
    }
}
