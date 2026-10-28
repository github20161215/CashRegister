<?php

declare(strict_types=1);

namespace app\services\license;

use JsonException;

/**
 * Canonical JSON for the license schema.
 *
 * License payloads deliberately contain only strings, integers, booleans, null,
 * lists and string-keyed objects. Floats are rejected because full RFC 8785
 * number canonicalisation is not needed and must not be implemented by guesswork.
 */
final class LicenseCanonicalizer
{
    public static function encode(array $value): string
    {
        try {
            return json_encode(
                self::normalize($value, '$'),
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_LINE_TERMINATORS
                | JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            throw new LicenseFailure('E_LICENSE_CANONICALIZATION', $e->getMessage());
        }
    }

    public static function digest(array $value): string
    {
        return hash('sha256', self::encode($value), true);
    }

    private static function normalize(mixed $value, string $path): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            if (is_string($value) && preg_match('//u', $value) !== 1) {
                throw new LicenseFailure('E_LICENSE_UTF8', "Invalid UTF-8 at {$path}");
            }
            return $value;
        }
        if (is_float($value)) {
            throw new LicenseFailure('E_LICENSE_FLOAT_UNSUPPORTED', "Float is not supported at {$path}");
        }
        if (!is_array($value)) {
            throw new LicenseFailure('E_LICENSE_TYPE_UNSUPPORTED', "Unsupported type at {$path}");
        }
        if (array_is_list($value)) {
            $out = [];
            foreach ($value as $i => $item) {
                $out[] = self::normalize($item, "{$path}[{$i}]");
            }
            return $out;
        }

        $keys = array_keys($value);
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new LicenseFailure('E_LICENSE_KEY_UNSUPPORTED', "Non-string key at {$path}");
            }
            if (preg_match('/^[\x20-\x7E]+$/D', $key) !== 1) {
                throw new LicenseFailure('E_LICENSE_KEY_UNSUPPORTED', "Non-ASCII key at {$path}");
            }
        }
        usort($keys, static fn(string $a, string $b): int => strcmp($a, $b));
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = self::normalize($value[$key], "{$path}.{$key}");
        }
        return $out;
    }
}
