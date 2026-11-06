<?php

declare(strict_types=1);

namespace app\services\license;

use FFI;
use Throwable;

/**
 * Windows DPAPI (LocalMachine) helper used for the offline clock HMAC key.
 *
 * PHP has no bundled DPAPI function; the fixed offline runtime loads the
 * bundled ffi extension so the service can call CryptProtectData /
 * CryptUnprotectData in-process without spawning powershell per request.
 * The extension is required only by this class; callers fail closed with
 * E_LICENSE_CLOCK_KEY_INVALID when it is unavailable.
 */
final class Dpapi
{
    private const CRYPTPROTECT_LOCAL_MACHINE = 0x4;
    private const MAX_BLOB_BYTES = 1048576;

    private static ?FFI $crypt32 = null;
    private static ?FFI $kernel32 = null;

    public static function protect(string $plain): string
    {
        return self::call(true, $plain);
    }

    public static function unprotect(string $protected): string
    {
        return self::call(false, $protected);
    }

    private static function call(bool $protect, string $input): string
    {
        if (!extension_loaded('ffi')) {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'PHP ffi extension is required for DPAPI');
        }
        if ($input === '') {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'DPAPI input is empty');
        }

        try {
            self::init();
            $crypt = self::$crypt32;
            $kernel = self::$kernel32;

            $in = $crypt->new('DATA_BLOB');
            $inBuffer = $crypt->new('unsigned char[' . strlen($input) . ']');
            FFI::memcpy($inBuffer, $input, strlen($input));
            $in->cbData = strlen($input);
            $in->pbData = FFI::addr($inBuffer[0]);

            $out = $crypt->new('DATA_BLOB');
            $ok = $protect
                ? $crypt->CryptProtectData(FFI::addr($in), null, null, null, null, self::CRYPTPROTECT_LOCAL_MACHINE, FFI::addr($out))
                : $crypt->CryptUnprotectData(FFI::addr($in), null, null, null, null, self::CRYPTPROTECT_LOCAL_MACHINE, FFI::addr($out));
            if ($ok === 0) {
                throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'DPAPI operation failed');
            }
            $size = (int)$out->cbData;
            if ($size < 1 || $size > self::MAX_BLOB_BYTES) {
                $kernel->LocalFree($out->pbData);
                throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'DPAPI output size is invalid');
            }
            $result = FFI::string($out->pbData, $size);
            $kernel->LocalFree($out->pbData);
            return $result;
        } catch (LicenseFailure $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new LicenseFailure('E_LICENSE_CLOCK_KEY_INVALID', 'DPAPI unavailable: ' . $e->getMessage());
        }
    }

    private static function init(): void
    {
        if (self::$crypt32 !== null) {
            return;
        }
        self::$crypt32 = FFI::cdef(<<<'C'
typedef struct _DATA_BLOB { unsigned long cbData; unsigned char *pbData; } DATA_BLOB;
int CryptProtectData(DATA_BLOB *pDataIn, void *szDataDescr, DATA_BLOB *pOptionalEntropy, void *pvReserved, void *pPromptStruct, unsigned long dwFlags, DATA_BLOB *pDataOut);
int CryptUnprotectData(DATA_BLOB *pDataIn, void *ppszDataDescr, DATA_BLOB *pOptionalEntropy, void *pvReserved, void *pPromptStruct, unsigned long dwFlags, DATA_BLOB *pDataOut);
C, 'crypt32.dll');
        self::$kernel32 = FFI::cdef('void *LocalFree(void *hMem);', 'kernel32.dll');
    }
}
