<?php

declare(strict_types=1);

/**
 * Test helper: continuously atomic-replace a target file. The parent kills
 * this process at arbitrary points to prove the live target never disappears.
 * Usage: php atomic-file-writer.php <target> [iterations]
 */

$root = dirname(__DIR__);
require $root . '/backend-interface-yii2.0.55/services/license/AtomicFile.php';

use app\services\license\AtomicFile;

$target = (string)($argv[1] ?? '');
$iterations = (int)($argv[2] ?? 1000000);
if ($target === '') {
    fwrite(STDERR, "target required\n");
    exit(2);
}
for ($i = 0; $i < $iterations; $i++) {
    $content = json_encode(['n' => $i, 'payload' => str_repeat('x', 64)], JSON_UNESCAPED_SLASHES) . "\n";
    if (!AtomicFile::replace($target, $content)) {
        // A killed process is expected; a normal failure is reported.
        fwrite(STDERR, "replace failed at {$i}\n");
        exit(3);
    }
    usleep(500);
}
