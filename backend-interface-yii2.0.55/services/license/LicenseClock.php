<?php

declare(strict_types=1);

namespace app\services\license;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Monotonic offline license clock (v1.3 §8.4).
 *
 * Two anchors are read on every license evaluation:
 *   - tbl_license_clock.last_trusted_utc / max_seen_utc (MySQL);
 *   - clock.state (HMAC-SHA256 protected JSON file).
 *
 * effectiveNow = max(systemUtc, db.last_trusted_utc, state.last_trusted_utc).
 * A rollback or a future jump is never allowed to roll license expiry back;
 * an anomaly keeps business routes closed until a vendor-signed clock-sync
 * document advances the anchors.
 *
 * The offline installer writes clock.state before any request creates the
 * tbl_license_clock row (a new-machine restore also deletes that row while
 * keeping clock.state). A missing row with a valid HMAC state and no
 * recorded anomaly history is therefore rebuilt from the signed state
 * instead of being flagged as 'db-missing': the state already carries the
 * monotonic anchors, so deleting the row cannot rewind time. A missing row
 * with a non-zero signed anomalyCount stays fail-closed.
 *
 * clock.state version 2 makes the one-time repair of the pre-fix installer
 * false positive explicit. Only a version 1 state with exactly one recorded
 * anomaly (the old installer bootstrap shape) and a matching db-missing row
 * may be migrated. The migrated state is written as version 2, so deleting
 * the database row again can never repeat the migration: the anomaly stays
 * latched until a vendor-signed clock-sync clears it.
 */
final class LicenseClock
{
    /** Written by this build; version 1 is the pre-fix installer state. */
    private const STATE_VERSION = 2;

    private const ANOMALY_SOURCES = [
        'rollback', 'future', 'issued-at', 'state-missing', 'state-invalid',
        'state-key-mismatch', 'state-installation-mismatch', 'key-invalid',
        'db-missing', 'state-write',
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $installationId,
        private readonly string $statePath,
        private readonly array $key,
        private readonly ?LicenseAuditService $audit = null,
        private readonly ?\Closure $systemNow = null,
        private readonly int $rollbackToleranceSeconds = 600,
        private readonly int $futureToleranceSeconds = 86400
    ) {
    }

    /**
     * @return array{
     *   effectiveNow:string,systemNow:string,lastTrustedUtc:string,maxSeenUtc:string,
     *   anomaly:bool,anomalyType:string,anomalyCount:int,source:string,
     *   stateValid:bool,keyId:string,installationId:string
     * }
     */
    public function observe(?DateTimeImmutable $issuedAtFloor = null, bool $forcePersist = false): array
    {
        $system = $this->systemNow();
        $row = $this->readDbRow();
        $dbAnchor = $row !== null ? $this->parseUtc($row['last_trusted_utc'] ?? null) : null;
        $dbMax = $row !== null ? $this->parseUtc($row['max_seen_utc'] ?? null) : null;
        $dbCount = $row !== null ? (int)($row['anomaly_count'] ?? 0) : 0;
        $previousSource = $row !== null ? (string)($row['last_source'] ?? '') : '';
        $previousAnomalyAt = $row !== null ? $this->parseUtc($row['last_anomaly_at'] ?? null) : null;

        $stateExists = is_file($this->statePath);
        $state = $this->readState($stateExists);
        $stateAnchor = $state['doc'] !== null ? $this->parseUtc($state['doc']['lastTrustedUtc'] ?? null) : null;
        $stateMax = $state['doc'] !== null ? $this->parseUtc($state['doc']['maxSeenUtc'] ?? null) : null;
        $stateCount = $state['doc'] !== null ? max(0, (int)($state['doc']['anomalyCount'] ?? 0)) : 0;
        $stateVersion = $state['doc'] !== null ? (int)($state['doc']['version'] ?? 0) : 0;

        $bootstrap = $row === null && !$stateExists;
        $anchor = $this->maxDate($dbAnchor, $stateAnchor);
        $maxSeen = $this->maxDate($dbMax, $stateMax);
        $count = max($dbCount, $stateCount);

        if ($bootstrap) {
            $anchor = $system;
            $maxSeen = $system;
            $count = 0;
        }

        $currentAnomaly = null;
        if ($bootstrap) {
            if ($issuedAtFloor !== null && $this->isBefore($system, $issuedAtFloor, $this->rollbackToleranceSeconds)) {
                $currentAnomaly = 'issued-at';
            }
        } elseif ($state['error'] !== null) {
            $currentAnomaly = $state['error'];
        } elseif ($row === null) {
            // No DB row yet, but the state above is valid and signed. A fresh
            // install writes clock.state with anomalyCount=0 before any
            // request creates the row; treat the state anchors as
            // authoritative and let persist() rebuild the row below. If the
            // signed state already records anomaly history, a missing row
            // must not clear the latch, so stay fail-closed.
            if ($stateAnchor === null || $stateMax === null) {
                $currentAnomaly = 'state-invalid';
            } elseif ($stateCount > 0) {
                $currentAnomaly = 'db-missing';
            }
        } elseif ($maxSeen !== null && $this->isBefore($system, $maxSeen, $this->rollbackToleranceSeconds)) {
            $currentAnomaly = 'rollback';
        } elseif ($maxSeen !== null && $system->getTimestamp() > $maxSeen->getTimestamp() + $this->futureToleranceSeconds) {
            $currentAnomaly = 'future';
        } elseif ($issuedAtFloor !== null && $this->isBefore($system, $issuedAtFloor, $this->rollbackToleranceSeconds)) {
            $currentAnomaly = 'issued-at';
        }

        // Anomalies are latched: correcting the system clock does not clear
        // the restriction (v1.3 §8.4). Only a vendor-signed clock-sync does
        // (advance() writes last_source='clock-sync').
        $anomaly = $currentAnomaly;
        // A pre-fix build latched 'db-missing' on every fresh install: the
        // installer wrote an anomalyCount=0 state, the first evaluation
        // created the row with last_source='db-missing' and count 1. This
        // exact shape may be migrated once. The version 2 state produced by
        // persist() is the durable marker that prevents a later row deletion
        // from clearing a genuine anomaly the same way.
        $legacyDbMissing = $previousSource === 'db-missing'
            && $state['error'] === null
            && $stateVersion === 1
            && $stateCount === 1
            && $dbCount === 1
            && $stateAnchor !== null
            && $stateMax !== null;
        if (!$bootstrap && $previousSource !== ''
            && in_array($previousSource, self::ANOMALY_SOURCES, true)
            && !$legacyDbMissing) {
            $anomaly = $previousSource;
        }

        $anchorForEval = $anchor ?? $system;
        $maxForEval = $maxSeen ?? $system;
        if (in_array($anomaly, ['rollback', 'future', 'issued-at'], true)) {
            // Never evaluate with an untrusted system time (behind or ahead).
            $effective = $this->maxDate($anchorForEval, $maxForEval) ?? $system;
        } else {
            $effective = $this->maxDate($system, $anchorForEval, $maxForEval) ?? $system;
        }

        $lastAnomalyAt = $previousAnomalyAt;
        if ($anomaly !== null) {
            if ($previousSource !== $anomaly) {
                $count++;
                $lastAnomalyAt = $system;
            }
            $source = $anomaly;
        } else {
            $source = in_array($previousSource, self::ANOMALY_SOURCES, true)
                ? 'system'
                : ($previousSource !== '' ? $previousSource : 'system');
        }

        $newAnchor = $this->maxDate($anchorForEval, $effective) ?? $effective;
        $newMax = $maxSeen;
        if (!in_array($anomaly, ['rollback', 'future', 'issued-at'], true)) {
            $newMax = $this->maxDate($maxSeen, $system);
        }

        $needPersist = $bootstrap
            || $forcePersist
            || $row === null
            || $source !== $previousSource
            || $lastAnomalyAt !== $previousAnomalyAt
            || $dbAnchor === null
            || $newAnchor->getTimestamp() >= $dbAnchor->getTimestamp() + 60
            || $dbMax === null
            || ($newMax !== null && $newMax->getTimestamp() >= $dbMax->getTimestamp() + 60);

        $stateValid = $state['error'] === null;
        $stateError = null;
        if ($needPersist) {
            $final = $this->persist($newAnchor, $newMax ?? $system, $count, $lastAnomalyAt, $source);
            $newAnchor = $final['lastTrustedUtc'];
            $newMax = $final['maxSeenUtc'];
            $count = $final['anomalyCount'];
            $source = $final['source'];
            $stateError = $final['stateError'];
            $stateValid = $stateError === null;
            if ($stateError !== null) {
                $anomaly = $stateError;
                $source = $stateError;
            }
        }

        if ($anomaly !== null && !in_array($anomaly, self::ANOMALY_SOURCES, true)) {
            $anomaly = 'state-invalid';
        }

        return [
            'effectiveNow' => $this->formatUtc($effective),
            'systemNow' => $this->formatUtc($system),
            'lastTrustedUtc' => $this->formatUtc($newAnchor),
            'maxSeenUtc' => $this->formatUtc($newMax ?? $system),
            'anomaly' => $anomaly !== null,
            'anomalyType' => $anomaly ?? 'none',
            'anomalyCount' => $count,
            'source' => $source,
            'stateValid' => $stateValid,
            'keyId' => (string)($this->key['keyId'] ?? ''),
            'installationId' => $this->installationId,
        ];
    }

    /**
     * Vendor-signed clock-sync: the signed trusted time is authoritative and
     * corrects a bogus future anchor. Replay/sequence protection lives in
     * LicenseClockSyncService.
     */
    public function advance(DateTimeImmutable $trustedUtc, string $source = 'clock-sync'): array
    {
        $system = $this->systemNow();
        $trusted = $trustedUtc->setTimezone(new DateTimeZone('UTC'));
        $min = new DateTimeImmutable('2020-01-01T00:00:00Z', new DateTimeZone('UTC'));
        $max = $system->modify('+10 years');
        if ($trusted < $min || $trusted > $max) {
            throw new LicenseFailure('E_LICENSE_CLOCK_SYNC_INVALID', 'Clock sync trusted time is out of range');
        }
        $row = $this->readDbRow();
        $state = $this->readState(is_file($this->statePath));
        $count = max(
            $row !== null ? (int)($row['anomaly_count'] ?? 0) : 0,
            $state['doc'] !== null ? (int)($state['doc']['anomalyCount'] ?? 0) : 0
        );
        $final = $this->persist($trusted, $trusted, $count, null, $source, true);
        return [
            'effectiveNow' => $this->formatUtc($trusted),
            'systemNow' => $this->formatUtc($system),
            'lastTrustedUtc' => $this->formatUtc($final['lastTrustedUtc']),
            'maxSeenUtc' => $this->formatUtc($final['maxSeenUtc']),
            'anomaly' => $final['stateError'] !== null,
            'anomalyType' => $final['stateError'] ?? 'none',
            'anomalyCount' => $final['anomalyCount'],
            'source' => $final['source'],
            'stateValid' => $final['stateError'] === null,
            'keyId' => (string)($this->key['keyId'] ?? ''),
            'installationId' => $this->installationId,
        ];
    }

    /**
     * @return array{lastTrustedUtc:DateTimeImmutable,maxSeenUtc:DateTimeImmutable,anomalyCount:int,source:string,stateError:?string}
     */
    private function persist(
        DateTimeImmutable $anchor,
        DateTimeImmutable $maxSeen,
        int $count,
        ?DateTimeImmutable $lastAnomalyAt,
        string $source,
        bool $authoritative = false
    ): array {
        $now = $this->systemNow();
        $anchorDb = $this->formatDb($anchor);
        $maxDb = $this->formatDb($maxSeen);
        $anomalyAtDb = $lastAnomalyAt !== null ? $this->formatDb($lastAnomalyAt) : null;
        $updatedAtDb = $this->formatDb($now);
        $stateHash = $this->stateHash($anchor, $maxSeen, $count, $now);

        $anchorUpdate = $authoritative
            ? 'last_trusted_utc=VALUES(last_trusted_utc),max_seen_utc=VALUES(max_seen_utc)'
            : 'last_trusted_utc=GREATEST(last_trusted_utc,VALUES(last_trusted_utc)),'
                . 'max_seen_utc=GREATEST(max_seen_utc,VALUES(max_seen_utc))';
        $this->pdo->prepare(
            'INSERT INTO tbl_license_clock
             (installation_id,last_trusted_utc,max_seen_utc,anomaly_count,last_anomaly_at,
              last_source,state_hash,updated_at)
             VALUES (:installation,:anchor,:max_seen,:count,:anomaly_at,:source,:state_hash,:updated)
             ON DUPLICATE KEY UPDATE '
            . $anchorUpdate . ',
              anomaly_count=GREATEST(anomaly_count,VALUES(anomaly_count)),
              last_anomaly_at=COALESCE(VALUES(last_anomaly_at),last_anomaly_at),
              last_source=VALUES(last_source),
              state_hash=VALUES(state_hash),
              updated_at=VALUES(updated_at)'
        )->execute([
            ':installation' => $this->installationId,
            ':anchor' => $anchorDb,
            ':max_seen' => $maxDb,
            ':count' => max(0, $count),
            ':anomaly_at' => $anomalyAtDb,
            ':source' => $source,
            ':state_hash' => $stateHash,
            ':updated' => $updatedAtDb,
        ]);

        $row = $this->readDbRow();
        $finalAnchor = $this->parseUtc($row['last_trusted_utc'] ?? null) ?? $anchor;
        $finalMax = $this->parseUtc($row['max_seen_utc'] ?? null) ?? $maxSeen;
        $finalCount = (int)($row['anomaly_count'] ?? $count);
        $finalSource = (string)($row['last_source'] ?? $source);
        $finalUpdated = $this->parseUtc($row['updated_at'] ?? null) ?? $now;

        $stateError = null;
        if (($this->key['key'] ?? '') === '') {
            $stateError = 'key-invalid';
        } else {
            $written = $this->writeState($finalAnchor, $finalMax, $finalCount, $finalUpdated);
            if (!$written) {
                $stateError = 'state-write';
            }
        }

        return [
            'lastTrustedUtc' => $finalAnchor,
            'maxSeenUtc' => $finalMax,
            'anomalyCount' => $finalCount,
            'source' => $finalSource,
            'stateError' => $stateError,
        ];
    }

    private function writeState(
        DateTimeImmutable $anchor,
        DateTimeImmutable $maxSeen,
        int $count,
        DateTimeImmutable $updatedAt
    ): bool {
        $doc = [
            'version' => self::STATE_VERSION,
            'keyId' => (string)$this->key['keyId'],
            'installationId' => $this->installationId,
            'lastTrustedUtc' => $this->formatUtc($anchor),
            'maxSeenUtc' => $this->formatUtc($maxSeen),
            'anomalyCount' => max(0, $count),
            'updatedAt' => $this->formatUtc($updatedAt),
        ];
        $doc['hmac'] = $this->hmac($doc);
        $json = json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            return false;
        }
        // Atomic replace: the live clock.state is never unlinked.
        return AtomicFile::replace($this->statePath, $json . "\n");
    }

    /**
     * @return array{doc:?array,error:?string}
     */
    private function readState(bool $exists): array
    {
        if (!$exists) {
            return ['doc' => null, 'error' => 'state-missing'];
        }
        if (($this->key['key'] ?? '') === '') {
            return ['doc' => null, 'error' => 'key-invalid'];
        }
        $raw = @file_get_contents($this->statePath);
        $doc = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($doc)
            || !in_array((int)($doc['version'] ?? 0), [1, self::STATE_VERSION], true)
            || !is_string($doc['keyId'] ?? null)
            || !is_string($doc['installationId'] ?? null)
            || !is_string($doc['lastTrustedUtc'] ?? null)
            || !is_string($doc['maxSeenUtc'] ?? null)
            || !is_string($doc['hmac'] ?? null)) {
            return ['doc' => null, 'error' => 'state-invalid'];
        }
        if (!hash_equals((string)$this->key['keyId'], (string)$doc['keyId'])) {
            return ['doc' => null, 'error' => 'state-key-mismatch'];
        }
        if (!hash_equals($this->installationId, (string)$doc['installationId'])) {
            return ['doc' => null, 'error' => 'state-installation-mismatch'];
        }
        $signature = base64_decode((string)$doc['hmac'], true);
        if ($signature === false || strlen($signature) !== 32
            || !hash_equals($this->hmac($doc), (string)$doc['hmac'])) {
            return ['doc' => null, 'error' => 'state-invalid'];
        }
        return ['doc' => $doc, 'error' => null];
    }

    private function hmac(array $doc): string
    {
        unset($doc['hmac']);
        return base64_encode(hash_hmac(
            'sha256',
            LicenseCanonicalizer::encode($doc),
            (string)$this->key['key'],
            true
        ));
    }

    private function stateHash(
        DateTimeImmutable $anchor,
        DateTimeImmutable $maxSeen,
        int $count,
        DateTimeImmutable $updatedAt
    ): string {
        return hash('sha256', LicenseCanonicalizer::encode([
            'version' => self::STATE_VERSION,
            'keyId' => (string)$this->key['keyId'],
            'installationId' => $this->installationId,
            'lastTrustedUtc' => $this->formatUtc($anchor),
            'maxSeenUtc' => $this->formatUtc($maxSeen),
            'anomalyCount' => max(0, $count),
            'updatedAt' => $this->formatUtc($updatedAt),
        ]));
    }

    private function readDbRow(): ?array
    {
        try {
            $st = $this->pdo->prepare(
                'SELECT * FROM tbl_license_clock WHERE installation_id=:id LIMIT 1'
            );
            $st->execute([':id' => $this->installationId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Throwable $e) {
            throw new LicenseFailure('E_LICENSE_CLOCK_DB', $e->getMessage());
        }
    }

    private function systemNow(): DateTimeImmutable
    {
        $now = $this->systemNow !== null ? ($this->systemNow)() : new DateTimeImmutable('now');
        if (!$now instanceof DateTimeImmutable) {
            $now = new DateTimeImmutable((string)$now);
        }
        return $now->setTimezone(new DateTimeZone('UTC'));
    }

    private function parseUtc(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private function isBefore(DateTimeImmutable $a, DateTimeImmutable $b, int $toleranceSeconds): bool
    {
        return $a->getTimestamp() < $b->getTimestamp() - max(0, $toleranceSeconds);
    }

    private function maxDate(?DateTimeImmutable ...$dates): ?DateTimeImmutable
    {
        $max = null;
        foreach ($dates as $date) {
            if ($date !== null && ($max === null || $date->getTimestamp() > $max->getTimestamp())) {
                $max = $date;
            }
        }
        return $max;
    }

    private function formatUtc(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private function formatDb(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
