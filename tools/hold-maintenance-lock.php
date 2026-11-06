<?php

declare(strict_types=1);

// Test helper: hold the shared backup/restore flock for a short time.
$path = $argv[1] ?? '';
$seconds = max(1, (int)($argv[2] ?? 5));
if ($path === '') {
    fwrite(STDERR, "missing lock path\n");
    exit(2);
}
$fh = fopen($path, 'c');
if ($fh === false || !flock($fh, LOCK_EX)) {
    fwrite(STDERR, "cannot lock\n");
    exit(2);
}
echo "LOCKED\n";
flush();
sleep($seconds);
flock($fh, LOCK_UN);
fclose($fh);
