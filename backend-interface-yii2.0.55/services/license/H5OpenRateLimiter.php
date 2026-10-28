<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;

final class H5OpenRateLimiter
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly int $windowSeconds = 60,
        private readonly int $maxFailures = 20,
        private readonly int $maxAttempts = 100
    ) {
    }

    public function assertAllowed(string $ip, string $qrToken): void
    {
        $ipHash = hash('sha256', $ip);
        $qrHash = hash('sha256', $qrToken);
        $subjectHash = hash('sha256', $ipHash . '|' . $qrHash);
        $since = gmdate('Y-m-d H:i:s', time() - max(1, $this->windowSeconds));
        $st = $this->pdo->prepare(
            'SELECT COUNT(*) AS total,
                    COALESCE(SUM(CASE WHEN success=0 THEN 1 ELSE 0 END),0) AS failures
               FROM tbl_h5_open_attempts
              WHERE subject_hash=:subject AND attempted_at>=:since'
        );
        $st->execute([':subject' => $subjectHash, ':since' => $since]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'failures' => 0];
        if ((int)$row['failures'] >= $this->maxFailures || (int)$row['total'] >= $this->maxAttempts) {
            throw new LicenseFailure('E_H5_RATE_LIMITED', 'Too many H5 session-open attempts');
        }
    }

    public function record(
        string $ip,
        string $qrToken,
        bool $success,
        string $failureCode = ''
    ): void {
        $ipHash = hash('sha256', $ip);
        $qrHash = hash('sha256', $qrToken);
        $this->pdo->prepare(
            'INSERT INTO tbl_h5_open_attempts
             (subject_hash,ip_hash,qr_hash,success,failure_code,attempted_at)
             VALUES (:subject,:ip_hash,:qr_hash,:success,:failure_code,:attempted)'
        )->execute([
            ':subject' => hash('sha256', $ipHash . '|' . $qrHash),
            ':ip_hash' => $ipHash,
            ':qr_hash' => $qrHash,
            ':success' => $success ? 1 : 0,
            ':failure_code' => substr($failureCode, 0, 64),
            ':attempted' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function cleanup(int $olderThanDays = 7, int $batchSize = 5000): int
    {
        $st = $this->pdo->prepare(
            'DELETE FROM tbl_h5_open_attempts WHERE attempted_at<:cutoff
              ORDER BY id ASC LIMIT :limit'
        );
        $st->bindValue(':cutoff', gmdate('Y-m-d H:i:s', time() - max(0, $olderThanDays) * 86400));
        $st->bindValue(':limit', max(1, $batchSize), PDO::PARAM_INT);
        $st->execute();
        return $st->rowCount();
    }
}
