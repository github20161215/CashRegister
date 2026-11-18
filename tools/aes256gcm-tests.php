<?php

declare(strict_types=1);

/**
 * AES-256-GCM adapter / TokenCipher / BackupContainer matrix.
 *
 * Modes
 *   --mode=full            both libsodium AES and OpenSSL must be available
 *   --mode=openssl-only    libsodium AES disabled (old CPU simulation)
 *   --mode=unavailable     neither backend usable (fail-closed simulation)
 *   --mode=auto            pick from the actual runtime capabilities
 *
 * Use the staged PHP for mode=full:
 *   offline/staging/server/php/php.exe -c offline/staging/server/php/php.ini \
 *     tools/aes256gcm-tests.php --mode=full
 *
 * Simulate an old CPU (sodium extension intact, AES-NI unavailable):
 *   ...php.exe -d disable_functions=sodium_crypto_aead_aes256gcm_is_available,sodium_crypto_aead_aes256gcm_encrypt,sodium_crypto_aead_aes256gcm_decrypt \
 *     tools/aes256gcm-tests.php --mode=openssl-only
 *
 * Simulate no authenticated encryption at all:
 *   ...php.exe -d disable_functions=sodium_crypto_aead_aes256gcm_is_available,sodium_crypto_aead_aes256gcm_encrypt,sodium_crypto_aead_aes256gcm_decrypt,openssl_encrypt,openssl_decrypt,openssl_get_cipher_methods \
 *     tools/aes256gcm-tests.php --mode=unavailable
 */

$root = dirname(__DIR__);
$services = $root . '/backend-interface-yii2.0.55/services';
require $services . '/crypto/Aes256Gcm.php';
require $services . '/license/LicenseFailure.php';
require $services . '/license/TokenCipher.php';
require $services . '/backup/BackupContainer.php';

use app\services\backup\BackupContainer;
use app\services\crypto\Aes256Gcm;
use app\services\license\LicenseFailure;
use app\services\license\TokenCipher;

$mode = 'auto';
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--mode=')) $mode = substr($arg, 7);
}
$sodium = Aes256Gcm::sodiumAvailable();
$openssl = Aes256Gcm::opensslAvailable();
if ($mode === 'auto') {
    $mode = ($sodium && $openssl) ? 'full' : ($openssl ? 'openssl-only' : 'unavailable');
}
if ($mode === 'full' && !($sodium && $openssl)) {
    fwrite(STDERR, "mode=full requires both sodium AES and OpenSSL aes-256-gcm\n");
    exit(2);
}
if ($mode === 'openssl-only' && ($sodium || !$openssl)) {
    fwrite(STDERR, "mode=openssl-only requires sodium AES disabled and OpenSSL enabled\n");
    exit(2);
}
if ($mode === 'unavailable' && ($sodium || $openssl)) {
    fwrite(STDERR, "mode=unavailable requires both backends disabled\n");
    exit(2);
}
if (!in_array($mode, ['full', 'openssl-only', 'unavailable'], true)) {
    fwrite(STDERR, "unknown mode: {$mode}\n");
    exit(2);
}

$passCount = 0;
$failCount = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passCount, $failCount;
    if ($ok) {
        $passCount++;
        echo "PASS {$name}\n";
    } else {
        $failCount++;
        echo "FAIL {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

function expectThrowable(string $name, string $class, callable $fn): void
{
    try {
        $fn();
        check($name, false, 'no exception');
    } catch (\Throwable $e) {
        check($name, $e instanceof $class, get_class($e) . ': ' . $e->getMessage());
    }
}

function expectLicenseFailure(string $name, string $code, callable $fn): void
{
    try {
        $fn();
        check($name, false, 'no exception');
    } catch (LicenseFailure $e) {
        check($name, $e->errorCode() === $code, $e->errorCode());
    }
}

function writePayload(string $path, int $bytes): string
{
    $data = '';
    while (strlen($data) < $bytes) {
        $data .= random_bytes(min(65536, $bytes - strlen($data)));
    }
    file_put_contents($path, $data);
    return $data;
}

function copyFile(string $source, string $target): void
{
    if (!copy($source, $target)) throw new RuntimeException("cannot copy {$source}");
}

echo "=== AES-256-GCM matrix mode={$mode} (sodium=" . ($sodium ? 'yes' : 'no')
    . ", openssl=" . ($openssl ? 'yes' : 'no') . ") ===\n";

if ($mode === 'unavailable') {
    check('unavailable: isAvailable=false', Aes256Gcm::isAvailable() === false);
    check('unavailable: backend()=unavailable', Aes256Gcm::backend() === 'unavailable');
    check('unavailable: sodiumAvailable=false', Aes256Gcm::sodiumAvailable() === false);
    check('unavailable: opensslAvailable=false', Aes256Gcm::opensslAvailable() === false);
    Aes256Gcm::forceBackend('sodium');
    check('unavailable: forcing sodium is still unavailable', Aes256Gcm::backend() === 'unavailable');
    Aes256Gcm::forceBackend('openssl');
    check('unavailable: forcing openssl is still unavailable', Aes256Gcm::backend() === 'unavailable');
    Aes256Gcm::forceBackend(null);
    check('unavailable: automatic backend is unavailable', Aes256Gcm::backend() === 'unavailable');
    expectThrowable(
        'unavailable: encrypt throws',
        RuntimeException::class,
        static fn(): string => Aes256Gcm::encrypt('x', 'ad', random_bytes(12), random_bytes(32))
    );
    check('unavailable: decrypt returns false', Aes256Gcm::decrypt(str_repeat("\0", 16), 'ad', random_bytes(12), random_bytes(32)) === false);
    expectThrowable(
        'unavailable: invalid forced backend rejected',
        InvalidArgumentException::class,
        static function (): void { Aes256Gcm::forceBackend('chacha20'); }
    );

    $fakePayload = [
        'version' => 'v1',
        'nonce' => base64_encode(random_bytes(12)),
        'tag' => base64_encode(random_bytes(16)),
        'ciphertext' => base64_encode('x'),
    ];
    $cipher = new TokenCipher(['v1' => base64_encode(random_bytes(32))], 'v1');
    expectThrowable(
        'unavailable: TokenCipher encrypt fails closed',
        RuntimeException::class,
        static fn(): array => $cipher->encrypt('secret')
    );
    expectLicenseFailure(
        'unavailable: TokenCipher decrypt fails closed',
        'E_TOKEN_DECRYPT_FAILED',
        static fn(): string => $cipher->decrypt($fakePayload)
    );

    $workDir = $root . '/work/aes256gcm-2026.11.12.1/unavailable';
    if (!is_dir($workDir) && !mkdir($workDir, 0770, true) && !is_dir($workDir)) {
        fwrite(STDERR, "cannot create {$workDir}\n");
        exit(2);
    }
    $plain = $workDir . '/payload.bin';
    file_put_contents($plain, 'payload');
    expectThrowable(
        'unavailable: BackupContainer create fails closed',
        RuntimeException::class,
        static function () use ($plain, $workDir): void {
            BackupContainer::create($plain, $workDir . '/x.lsfbak', [], random_bytes(32), [
                ['type' => 'local-dpapi', 'keyId' => 'k', 'nonce' => base64_encode(random_bytes(12)), 'wrappedDek' => base64_encode(random_bytes(48))],
            ]);
        }
    );
    expectThrowable(
        'unavailable: wrapLocal fails closed',
        RuntimeException::class,
        static fn(): array => BackupContainer::wrapLocal(random_bytes(32), random_bytes(32))
    );
    expectThrowable(
        'unavailable: wrapPassphrase fails closed',
        RuntimeException::class,
        static fn(): array => BackupContainer::wrapPassphrase(random_bytes(32), 'correct horse battery staple')
    );
    echo "\n===== AES256GCM mode={$mode} PASS={$passCount} FAIL={$failCount} =====\n";
    exit($failCount === 0 ? 0 : 1);
}

// ---------------------------------------------------------------------------
// A. Adapter matrix for every available backend.
// ---------------------------------------------------------------------------
$ad = 'lsf-test-aad';
$plaintext = 'aes-256-gcm-plaintext';
$key = random_bytes(Aes256Gcm::KEY_BYTES);
$nonce = random_bytes(Aes256Gcm::NONCE_BYTES);

$backends = ($mode === 'full') ? ['sodium', 'openssl'] : ['openssl'];
foreach ($backends as $backend) {
    Aes256Gcm::forceBackend($backend);
    check("{$backend}: backend() honours force", Aes256Gcm::backend() === $backend);

    $ct = Aes256Gcm::encrypt($plaintext, $ad, $nonce, $key);
    check("{$backend}: ciphertext is pt+tag", strlen($ct) === strlen($plaintext) + Aes256Gcm::TAG_BYTES);
    check("{$backend}: roundtrip", Aes256Gcm::decrypt($ct, $ad, $nonce, $key) === $plaintext);

    $empty = Aes256Gcm::encrypt('', $ad, $nonce, $key);
    check("{$backend}: empty plaintext ciphertext is tag only", strlen($empty) === Aes256Gcm::TAG_BYTES);
    check("{$backend}: empty plaintext roundtrip", Aes256Gcm::decrypt($empty, $ad, $nonce, $key) === '');

    $wrongKey = $key;
    $wrongKey[0] = chr(ord($wrongKey[0]) ^ 0x01);
    check("{$backend}: wrong key rejected", Aes256Gcm::decrypt($ct, $ad, $nonce, $wrongKey) === false);

    $tamperedCipher = $ct;
    $tamperedCipher[0] = chr(ord($tamperedCipher[0]) ^ 0x01);
    check("{$backend}: tampered ciphertext rejected", Aes256Gcm::decrypt($tamperedCipher, $ad, $nonce, $key) === false);

    $tamperedTag = $ct;
    $last = strlen($tamperedTag) - 1;
    $tamperedTag[$last] = chr(ord($tamperedTag[$last]) ^ 0x01);
    check("{$backend}: tampered tag rejected", Aes256Gcm::decrypt($tamperedTag, $ad, $nonce, $key) === false);

    check("{$backend}: wrong AAD rejected", Aes256Gcm::decrypt($ct, $ad . 'x', $nonce, $key) === false);

    expectThrowable(
        "{$backend}: short nonce rejected on encrypt",
        InvalidArgumentException::class,
        static fn(): string => Aes256Gcm::encrypt('x', 'ad', random_bytes(11), random_bytes(32))
    );
    expectThrowable(
        "{$backend}: long nonce rejected on encrypt",
        InvalidArgumentException::class,
        static fn(): string => Aes256Gcm::encrypt('x', 'ad', random_bytes(13), random_bytes(32))
    );
    check("{$backend}: short nonce rejected on decrypt", Aes256Gcm::decrypt($ct, $ad, random_bytes(11), $key) === false);
    expectThrowable(
        "{$backend}: short key rejected on encrypt",
        InvalidArgumentException::class,
        static fn(): string => Aes256Gcm::encrypt('x', 'ad', random_bytes(12), random_bytes(31))
    );
    check("{$backend}: short key rejected on decrypt", Aes256Gcm::decrypt($ct, $ad, $nonce, random_bytes(31)) === false);
    check("{$backend}: short tag/ciphertext rejected", Aes256Gcm::decrypt(random_bytes(15), $ad, $nonce, $key) === false);
}

if ($mode === 'full') {
    Aes256Gcm::forceBackend('sodium');
    $sodiumCipher = Aes256Gcm::encrypt($plaintext, $ad, $nonce, $key);
    Aes256Gcm::forceBackend('openssl');
    $opensslCipher = Aes256Gcm::encrypt($plaintext, $ad, $nonce, $key);
    check('cross: sodium and openssl produce identical ciphertext', $sodiumCipher === $opensslCipher);

    Aes256Gcm::forceBackend('sodium');
    check('cross: sodium encrypt -> openssl decrypt', Aes256Gcm::decrypt($opensslCipher, $ad, $nonce, $key) === $plaintext);
    Aes256Gcm::forceBackend('openssl');
    check('cross: openssl encrypt -> sodium decrypt', Aes256Gcm::decrypt($sodiumCipher, $ad, $nonce, $key) === $plaintext);

    Aes256Gcm::forceBackend(null);
    check('cloud/default: backend prefers sodium when available', Aes256Gcm::backend() === 'sodium');
    check('cloud/default: roundtrip on default backend', Aes256Gcm::decrypt(
        Aes256Gcm::encrypt($plaintext, $ad, $nonce, $key),
        $ad,
        $nonce,
        $key
    ) === $plaintext);
} else {
    Aes256Gcm::forceBackend(null);
    check('openssl-only: default backend is openssl', Aes256Gcm::backend() === 'openssl');
}

// ---------------------------------------------------------------------------
// B. TokenCipher.
// ---------------------------------------------------------------------------
$qrKey = base64_encode(random_bytes(Aes256Gcm::KEY_BYTES));
$tokenCipher = new TokenCipher(['v1' => $qrKey], 'v1');

Aes256Gcm::forceBackend('openssl');
$token = $tokenCipher->encrypt('table-token-secret');
check('TokenCipher: payload fields unchanged', array_keys($token) === ['version', 'nonce', 'tag', 'ciphertext']);
check(
    'TokenCipher: nonce/tag lengths unchanged',
    strlen((string)base64_decode($token['nonce'], true)) === 12
        && strlen((string)base64_decode($token['tag'], true)) === 16
);
check('TokenCipher: openssl roundtrip', $tokenCipher->decrypt($token) === 'table-token-secret');

$tokenTampered = $token;
$rawTokenCipher = base64_decode($tokenTampered['ciphertext'], true);
$rawTokenCipher[0] = chr(ord($rawTokenCipher[0]) ^ 0x01);
$tokenTampered['ciphertext'] = base64_encode($rawTokenCipher);
expectLicenseFailure('TokenCipher: tampered ciphertext rejected', 'E_TOKEN_DECRYPT_FAILED', static function () use ($tokenCipher, $tokenTampered): void {
    $tokenCipher->decrypt($tokenTampered);
});

$otherKeys = new TokenCipher([
    'v1' => $qrKey,
    'v2' => base64_encode(random_bytes(Aes256Gcm::KEY_BYTES)),
], 'v2');
check('TokenCipher: old keyVersion still decrypts', $otherKeys->decrypt($token) === 'table-token-secret');

$unknownCipher = new TokenCipher(['v9' => base64_encode(random_bytes(Aes256Gcm::KEY_BYTES))], 'v9');
expectLicenseFailure('TokenCipher: unknown key version rejected', 'E_TOKEN_KEY_UNKNOWN', static function () use ($unknownCipher, $token): void {
    $unknownCipher->decrypt($token);
});

if ($mode === 'full') {
    Aes256Gcm::forceBackend('sodium');
    $sodiumToken = $tokenCipher->encrypt('cross-token');
    Aes256Gcm::forceBackend('openssl');
    check('TokenCipher: sodium token -> openssl decrypt', $tokenCipher->decrypt($sodiumToken) === 'cross-token');

    Aes256Gcm::forceBackend('openssl');
    $opensslToken = $tokenCipher->encrypt('cross-token-2');
    Aes256Gcm::forceBackend('sodium');
    check('TokenCipher: openssl token -> sodium decrypt', $tokenCipher->decrypt($opensslToken) === 'cross-token-2');
}

// ---------------------------------------------------------------------------
// C. BackupContainer.
// ---------------------------------------------------------------------------
$workDir = $root . '/work/aes256gcm-2026.11.12.1/crypto-tests';
if (!is_dir($workDir) && !mkdir($workDir, 0770, true) && !is_dir($workDir)) {
    fwrite(STDERR, "cannot create {$workDir}\n");
    exit(2);
}
$payloadPath = $workDir . '/payload.bin';
$payloadBytes = writePayload($payloadPath, 2 * 1048576 + 12345);
$payloadSha = hash('sha256', $payloadBytes);
$dek = random_bytes(32);
$localKey = random_bytes(32);
$passphrase = 'correct horse battery staple';

/** @param list<array<string,mixed>> $recipients */
$createContainer = static function (string $backend, string $name, string $plain, string $dek, array $recipients) use ($workDir): string {
    Aes256Gcm::forceBackend($backend);
    $path = $workDir . '/' . $name;
    BackupContainer::create($plain, $path, ['label' => 'aes-gcm-backend-test', 'backend' => $backend], $dek, $recipients);
    return $path;
};
$decryptContainer = static function (string $backend, string $container, string $dek, string $outName): string {
    Aes256Gcm::forceBackend($backend);
    global $workDir;
    $out = $workDir . '/' . $outName;
    BackupContainer::decryptToFile($container, $dek, $out);
    return (string)file_get_contents($out);
};

Aes256Gcm::forceBackend('openssl');
$localRecipient = BackupContainer::wrapLocal($dek, $localKey);
$passRecipient = BackupContainer::wrapPassphrase($dek, $passphrase);
check('Backup: openssl local recipient type', ($localRecipient['type'] ?? '') === 'local-dpapi');
check('Backup: openssl passphrase recipient type', ($passRecipient['type'] ?? '') === 'argon2id');
check('Backup: openssl local unwrap', BackupContainer::unwrapLocal($localRecipient, $localKey) === $dek);
check('Backup: openssl passphrase unwrap', BackupContainer::unwrapPassphrase($passRecipient, $passphrase) === $dek);
expectThrowable('Backup: wrong passphrase rejected', RuntimeException::class, static function () use ($passRecipient): void {
    BackupContainer::unwrapPassphrase($passRecipient, 'wrong horse battery staple');
});

$opensslContainer = $createContainer('openssl', 'openssl.lsfbak', $payloadPath, $dek, [$localRecipient, $passRecipient]);
check('Backup: openssl container header created', BackupContainer::open($opensslContainer)['header']['payload']['cipher'] === 'aes-256-gcm-chunked');
$plainOut = $decryptContainer('openssl', $opensslContainer, $dek, 'openssl.out');
check('Backup: openssl create/decrypt full container', hash('sha256', $plainOut) === $payloadSha);

if ($mode === 'full') {
    check('Backup: openssl container -> sodium decrypt', hash('sha256', $decryptContainer('sodium', $opensslContainer, $dek, 'cross-sodium.out')) === $payloadSha);

    Aes256Gcm::forceBackend('sodium');
    $sodiumLocalRecipient = BackupContainer::wrapLocal($dek, $localKey);
    $sodiumPassRecipient = BackupContainer::wrapPassphrase($dek, $passphrase);
    $sodiumContainer = $createContainer('sodium', 'sodium.lsfbak', $payloadPath, $dek, [$sodiumLocalRecipient]);
    check('Backup: sodium container -> openssl decrypt', hash('sha256', $decryptContainer('openssl', $sodiumContainer, $dek, 'cross-openssl.out')) === $payloadSha);

    Aes256Gcm::forceBackend('openssl');
    check('Backup: sodium local wrap -> openssl unwrap', BackupContainer::unwrapLocal($sodiumLocalRecipient, $localKey) === $dek);
    check('Backup: sodium passphrase wrap -> openssl unwrap', BackupContainer::unwrapPassphrase($sodiumPassRecipient, $passphrase) === $dek);
}

// Header tamper: metadata change leaves the JSON valid but breaks the AAD.
$headerTampered = $workDir . '/header-tampered.lsfbak';
copyFile($opensslContainer, $headerTampered);
$raw = (string)file_get_contents($headerTampered);
$pos = strpos($raw, 'aes-gcm-backend-test');
if ($pos === false) {
    check('Backup: header tamper setup', false, 'metadata marker missing');
} else {
    $raw[$pos] = 'b';
    file_put_contents($headerTampered, $raw);
    check('Backup: tampered header still parses', is_array(BackupContainer::open($headerTampered)['header']));
    expectThrowable('Backup: tampered header rejected', RuntimeException::class, static function () use ($headerTampered, $dek, $workDir): void {
        Aes256Gcm::forceBackend('openssl');
        BackupContainer::decryptToFile($headerTampered, $dek, $workDir . '/header-tampered.out');
    });
}

$headerLength = (int)unpack('Nlength', substr((string)file_get_contents($opensslContainer), 8, 4))['length'];
$bodyOffset = strlen(BackupContainer::MAGIC) + 4 + $headerLength;
$chunkWant = min(BackupContainer::CHUNK_SIZE, strlen($payloadBytes));

$chunkTampered = $workDir . '/chunk-tampered.lsfbak';
copyFile($opensslContainer, $chunkTampered);
$raw = (string)file_get_contents($chunkTampered);
$raw[$bodyOffset + 4 + 10] = chr(ord($raw[$bodyOffset + 4 + 10]) ^ 0x01);
file_put_contents($chunkTampered, $raw);
expectThrowable('Backup: tampered chunk ciphertext rejected', RuntimeException::class, static function () use ($chunkTampered, $dek, $workDir): void {
    Aes256Gcm::forceBackend('openssl');
    BackupContainer::decryptToFile($chunkTampered, $dek, $workDir . '/chunk-tampered.out');
});

$tagTampered = $workDir . '/tag-tampered.lsfbak';
copyFile($opensslContainer, $tagTampered);
$raw = (string)file_get_contents($tagTampered);
$tagOffset = $bodyOffset + 4 + $chunkWant + BackupContainer::TAG_BYTES - 1;
$raw[$tagOffset] = chr(ord($raw[$tagOffset]) ^ 0x01);
file_put_contents($tagTampered, $raw);
expectThrowable('Backup: tampered chunk tag rejected', RuntimeException::class, static function () use ($tagTampered, $dek, $workDir): void {
    Aes256Gcm::forceBackend('openssl');
    BackupContainer::decryptToFile($tagTampered, $dek, $workDir . '/tag-tampered.out');
});

$truncated = $workDir . '/truncated.lsfbak';
$raw = (string)file_get_contents($opensslContainer);
file_put_contents($truncated, substr($raw, 0, -1));
expectThrowable('Backup: truncated container rejected', RuntimeException::class, static function () use ($truncated, $dek, $workDir): void {
    Aes256Gcm::forceBackend('openssl');
    BackupContainer::decryptToFile($truncated, $dek, $workDir . '/truncated.out');
});

$emptyPath = $workDir . '/empty.bin';
file_put_contents($emptyPath, '');
$emptyContainer = $createContainer('openssl', 'empty.lsfbak', $emptyPath, $dek, [$localRecipient]);
$emptyOut = $decryptContainer('openssl', $emptyContainer, $dek, 'empty.out');
check('Backup: empty payload container roundtrip', $emptyOut === '');

Aes256Gcm::forceBackend(null);

echo "\n===== AES256GCM mode={$mode} PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
