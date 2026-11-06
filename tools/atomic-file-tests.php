<?php

declare(strict_types=1);

/**
 * OFF-04 clock.state atomic-write tests.
 *
 * Proves:
 *   - normal replace changes content while the target always exists;
 *   - an injected failure (read-only target) leaves the old target intact;
 *   - killing a writer at arbitrary points never leaves the target missing.
 */

$root = dirname(__DIR__);
require $root . '/backend-interface-yii2.0.55/services/license/AtomicFile.php';

use app\services\license\AtomicFile;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "PASS {$name}\n";
    } else {
        $fail++;
        echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$workDir = $root . '/work/offline-off-04-2026-10-31/atomic-file-tests';
if (!is_dir($workDir) && !mkdir($workDir, 0770, true) && !is_dir($workDir)) {
    fwrite(STDERR, "cannot create {$workDir}\n");
    exit(2);
}
$target = $workDir . '/clock.state';
@unlink($target);

// 1. Normal atomic replace.
file_put_contents($target, "old\n");
$beforeExists = is_file($target);
$ok = AtomicFile::replace($target, "{\"n\":1}\n");
check('原子写：正常替换', $ok && is_file($target) && file_get_contents($target) === "{\"n\":1}\n");
check('原子写：替换前目标存在', $beforeExists);
check('原子写：无临时文件残留', glob($target . '.tmp-*') === []);

// 2. Injected failure: make the live target read-only, then replace. The old
// target must remain byte-identical and the temp copy must be cleaned up.
file_put_contents($target, "old-keep\n");
chmod($target, 0444);
$failed = AtomicFile::replace($target, "new-should-not-land\n");
$content = file_get_contents($target);
chmod($target, 0666);
check('原子写：替换失败返回 false', $failed === false);
check('原子写：替换失败旧目标仍在', is_file($target) && $content === "old-keep\n", (string)$content);
check('原子写：失败后清理临时文件', glob($target . '.tmp-*') === []);

// 3. Kill test: a writer replaces the file continuously; kill it at arbitrary
// points. MoveFileEx replacement keeps the target present.
$writer = $root . '/tools/atomic-file-writer.php';
$php = PHP_BINARY;
$missing = 0;
$invalid = 0;
$samples = 0;
for ($round = 0; $round < 5; $round++) {
    file_put_contents($target, "{\"n\":0}\n");
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open([$php, $writer, $target], $descriptors, $pipes);
    if (!is_resource($proc)) {
        check('原子写：启动 writer', false);
        break;
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 0.6;
    while (microtime(true) < $deadline) {
        $samples++;
        if (!is_file($target)) {
            $missing++;
            continue;
        }
        $raw = @file_get_contents($target);
        if (!is_string($raw) || json_decode($raw, true) === null) {
            $invalid++;
        }
    }
    @proc_terminate($proc, 9);
    @proc_close($proc);
    $raw = @file_get_contents($target);
    check(
        '原子写：kill 后目标有效（round ' . $round . '）',
        is_file($target) && is_string($raw) && json_decode($raw, true) !== null
    );
}
check('原子写：kill 期间目标从未缺失', $missing === 0, "missing={$missing} samples={$samples}");
check('原子写：kill 期间读取内容始终有效', $invalid === 0, "invalid={$invalid} samples={$samples}");

@unlink($target);
foreach (glob($target . '.tmp-*') ?: [] as $tmp) {
    @unlink($tmp);
}

echo "\n===== ATOMIC FILE PASS={$pass} FAIL={$fail} =====\n";
exit($fail === 0 ? 0 : 1);
