<?php

declare(strict_types=1);

namespace app\services\license;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Vendor-signed clock-sync document (clock-sync-<sequence>.lic).
 *
 * The document is the only way to clear a clock anomaly: the signed
 * trustedUtc is authoritative and replaces both anchors. Sequence and nonce
 * are monotonic so an old file cannot roll the clock back.
 */
final class LicenseClockSyncService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly LicenseVerifier $verifier,
        private readonly LicenseClock $clock,
        private readonly LicenseAuditService $audit
    ) {
    }

    public function import(array $envelope, LicenseScope $scope): array
    {
        $verified = $this->verifier->verify($envelope);
        $payload = $verified['payload'];

        if ($scope->deploymentMode !== 'offline') {
            throw new LicenseFailure('E_CLOCK_SYNC_MODE', 'Clock sync is only supported for offline installs');
        }
        if (($payload['documentType'] ?? '') !== 'clock-sync'
            || ($payload['deploymentMode'] ?? '') !== $scope->deploymentMode
            || !is_int($payload['sequence'] ?? null)
            || (int)$payload['sequence'] < 1
            || !is_string($payload['nonce'] ?? null)
            || strlen((string)$payload['nonce']) < 16
            || !is_string($payload['trustedUtc'] ?? null)) {
            throw new LicenseFailure('E_CLOCK_SYNC_PAYLOAD_INVALID', 'Invalid clock-sync payload');
        }
        if ($scope->deploymentMode === 'offline'
            && (string)($payload['installationId'] ?? '') !== $scope->installationId) {
            throw new LicenseFailure('E_CLOCK_SYNC_INSTALLATION_MISMATCH', 'Clock sync installation does not match');
        }
        if ($scope->deploymentMode === 'cloud'
            && (string)($payload['shopCode'] ?? '') !== $scope->shopCode) {
            throw new LicenseFailure('E_CLOCK_SYNC_SHOP_MISMATCH', 'Clock sync shop does not match');
        }
        try {
            $trusted = (new DateTimeImmutable((string)$payload['trustedUtc']))
                ->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            throw new LicenseFailure('E_CLOCK_SYNC_PAYLOAD_INVALID', 'Invalid trustedUtc');
        }

        $scopeKey = $scope->key();
        $sequence = (int)$payload['sequence'];
        $nonceHash = hash('sha256', (string)$payload['nonce']);
        $payloadHash = $verified['payloadHash'];
        $now = gmdate('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "INSERT IGNORE INTO tbl_license_clock_sync_state
                 (scope_key,last_sequence,last_nonce_hash,updated_at)
                 VALUES (:scope,0,'',:now)"
            )->execute([':scope' => $scopeKey, ':now' => $now]);
            $stateStmt = $this->pdo->prepare(
                'SELECT * FROM tbl_license_clock_sync_state WHERE scope_key=:scope FOR UPDATE'
            );
            $stateStmt->execute([':scope' => $scopeKey]);
            $state = $stateStmt->fetch(PDO::FETCH_ASSOC);
            if (!$state) {
                throw new LicenseFailure('E_CLOCK_SYNC_STATE_MISSING', 'Clock sync state row is missing');
            }

            $existingStmt = $this->pdo->prepare(
                'SELECT * FROM tbl_license_clock_syncs
                  WHERE scope_key=:scope AND nonce_hash=:nonce LIMIT 1 FOR UPDATE'
            );
            $existingStmt->execute([':scope' => $scopeKey, ':nonce' => $nonceHash]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if (!hash_equals((string)$existing['payload_hash'], $payloadHash)) {
                    throw new LicenseFailure('E_CLOCK_SYNC_NONCE_CONFLICT', 'Clock sync nonce was reused');
                }
                $this->pdo->commit();
                return [
                    'sequence' => (int)$existing['sequence'],
                    'trustedUtc' => (string)$existing['trusted_utc'],
                    'idempotent' => true,
                ];
            }
            if ($sequence <= (int)$state['last_sequence']) {
                throw new LicenseFailure('E_CLOCK_SYNC_SEQUENCE_STALE', 'Clock sync sequence is stale', [
                    'received' => $sequence,
                    'current' => (int)$state['last_sequence'],
                ]);
            }

            $this->pdo->prepare(
                'INSERT INTO tbl_license_clock_syncs
                 (scope_key,deployment_mode,shop_code,installation_id,sequence,trusted_utc,
                  nonce_hash,key_id,payload_json,payload_hash,signature,imported_at,created_at)
                 VALUES
                 (:scope,:mode,:shop,:installation,:sequence,:trusted,:nonce,:key_id,
                  :payload_json,:payload_hash,:signature,:imported,:created)'
            )->execute([
                ':scope' => $scopeKey,
                ':mode' => $scope->deploymentMode,
                ':shop' => $scope->shopCode,
                ':installation' => $scope->installationId,
                ':sequence' => $sequence,
                ':trusted' => $this->formatDb($trusted),
                ':nonce' => $nonceHash,
                ':key_id' => $verified['keyId'],
                ':payload_json' => LicenseCanonicalizer::encode($payload),
                ':payload_hash' => $payloadHash,
                ':signature' => (string)$envelope['signature'],
                ':imported' => $now,
                ':created' => $now,
            ]);
            $clockSnapshot = $this->clock->advance($trusted, 'clock-sync');
            $this->pdo->prepare(
                'UPDATE tbl_license_clock_sync_state
                    SET last_sequence=:sequence,last_nonce_hash=:nonce,updated_at=:updated
                  WHERE scope_key=:scope'
            )->execute([
                ':sequence' => $sequence,
                ':nonce' => $nonceHash,
                ':updated' => $now,
                ':scope' => $scopeKey,
            ]);
            $this->audit->record(null, 'license_clock_sync_imported', $scope, '', '', null, [
                'sequence' => $sequence,
                'trustedUtc' => $this->formatUtc($trusted),
                'clock' => $clockSnapshot,
            ]);
            $this->pdo->commit();
            return [
                'sequence' => $sequence,
                'trustedUtc' => $this->formatUtc($trusted),
                'idempotent' => false,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e instanceof LicenseFailure
                ? $e
                : new LicenseFailure('E_CLOCK_SYNC_IMPORT_FAILED', $e->getMessage());
        }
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
