<?php

declare(strict_types=1);

namespace app\services\license;

/**
 * Atomic single-file replacement for license state files.
 *
 * On Windows PHP rename() maps to MoveFileExW(MOVEFILE_REPLACE_EXISTING), i.e.
 * one filesystem operation. Unlike unlink+rename the live target is never
 * absent: the old file is replaced in place, or the operation fails and the
 * old file is untouched.
 */
final class AtomicFile
{
    public static function replace(string $path, string $contents): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return false;
        }

        // Remove stale temp files from a previous crashed writer. Never touch
        // the live target.
        foreach (glob($path . '.tmp-*', GLOB_NOSORT) ?: [] as $stale) {
            if (@filemtime($stale) !== false && @filemtime($stale) < time() - 3600) {
                @unlink($stale);
            }
        }

        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $contents, LOCK_EX) === false) {
            return false;
        }
        if (!@rename($tmp, $path)) {
            // The old target remains intact; drop only our temp copy.
            @unlink($tmp);
            return false;
        }
        return true;
    }
}
