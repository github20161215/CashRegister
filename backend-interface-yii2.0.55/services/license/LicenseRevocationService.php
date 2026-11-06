<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;

final class LicenseRevocationService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly LicenseVerifier $verifier,
        private readonly LicenseAuditService $audit,
        private readonly ?LicenseClock $clock = null
    ) {
    }

    public function import(array $envelope, LicenseScope $scope): array
    {
        $verified = $this->verifier->verify($envelope);
        $payload = $verified['payload'];
        if (($payload['documentType'] ?? '') !== 'revocation'
            || ($payload['deploymentMode'] ?? '') !== $scope->deploymentMode
            || !is_int($payload['sequence'] ?? null)
            || (int)$payload['sequence'] < 1
            || !is_string($payload['nonce'] ?? null)
            || strlen((string)$payload['nonce']) < 16
            || !is_array($payload['licenses'] ?? null)
            || $payload['licenses'] === []) {
            throw new LicenseFailure('E_REVOCATION_PAYLOAD_INVALID', 'Invalid revocation payload');
        }
        if ($scope->deploymentMode === 'cloud'
            && (string)($payload['shopCode'] ?? '') !== $scope->shopCode) {
            throw new LicenseFailure('E_REVOCATION_SHOP_MISMATCH', 'Revocation shop does not match scope');
        }
        if ($scope->deploymentMode === 'offline'
            && (string)($payload['installationId'] ?? '') !== $scope->installationId) {
            throw new LicenseFailure('E_REVOCATION_INSTALLATION_MISMATCH', 'Revocation installation does not match scope');
        }
        $revokedAt = strtotime((string)($payload['revokedAt'] ?? ''));
        if ($revokedAt === false) {
            throw new LicenseFailure('E_REVOCATION_DATE_INVALID', 'Invalid revocation time');
        }

        $licenseNos = [];
        foreach ($payload['licenses'] as $item) {
            $licenseNo = is_array($item) ? ($item['licenseNo'] ?? null) : $item;
            if (!is_string($licenseNo) || trim($licenseNo) === '') {
                throw new LicenseFailure('E_REVOCATION_LICENSE_INVALID', 'Invalid revoked license number');
            }
            $licenseNos[trim($licenseNo)] = true;
        }

        $scopeKey = $scope->key();
        $nonceHash = hash('sha256', (string)$payload['nonce']);
        $payloadJson = LicenseCanonicalizer::encode($payload);
        $now = gmdate('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "INSERT IGNORE INTO tbl_license_revocation_state
                 (scope_key,last_sequence,last_nonce_hash,updated_at)
                 VALUES (:scope,0,'',:now)"
            )->execute([':scope' => $scopeKey, ':now' => $now]);
            $stateStmt = $this->pdo->prepare(
                'SELECT * FROM tbl_license_revocation_state WHERE scope_key=:scope FOR UPDATE'
            );
            $stateStmt->execute([':scope' => $scopeKey]);
            $state = $stateStmt->fetch(PDO::FETCH_ASSOC);
            if (!$state) {
                throw new LicenseFailure('E_REVOCATION_STATE_MISSING', 'Revocation state row is missing');
            }

            $existingStmt = $this->pdo->prepare(
                'SELECT * FROM tbl_license_revocations
                  WHERE scope_key=:scope AND nonce_hash=:nonce LIMIT 1 FOR UPDATE'
            );
            $existingStmt->execute([':scope' => $scopeKey, ':nonce' => $nonceHash]);
            $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                if (!hash_equals((string)$existing['payload_hash'], $verified['payloadHash'])) {
                    throw new LicenseFailure('E_REVOCATION_NONCE_CONFLICT', 'Revocation nonce was reused');
                }
                $this->pdo->commit();
                return ['sequence' => (int)$existing['sequence'], 'idempotent' => true];
            }
            $sequence = (int)$payload['sequence'];
            if ($sequence <= (int)$state['last_sequence']) {
                throw new LicenseFailure('E_REVOCATION_SEQUENCE_STALE', 'Revocation sequence is stale', [
                    'received' => $sequence,
                    'current' => (int)$state['last_sequence'],
                ]);
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO tbl_license_revocations
                 (scope_key,deployment_mode,shop_code,installation_id,license_no,sequence,revoked_at,
                  nonce_hash,key_id,payload_json,payload_hash,signature,imported_at,created_at)
                 VALUES
                 (:scope,:mode,:shop,:installation,:license_no,:sequence,:revoked_at,
                  :nonce,:key_id,:payload_json,:payload_hash,:signature,:imported,:created)'
            );
            foreach (array_keys($licenseNos) as $licenseNo) {
                $insert->execute([
                    ':scope' => $scopeKey,
                    ':mode' => $scope->deploymentMode,
                    ':shop' => $scope->shopCode,
                    ':installation' => $scope->installationId,
                    ':license_no' => $licenseNo,
                    ':sequence' => $sequence,
                    ':revoked_at' => gmdate('Y-m-d H:i:s', $revokedAt),
                    ':nonce' => $nonceHash,
                    ':key_id' => $verified['keyId'],
                    ':payload_json' => $payloadJson,
                    ':payload_hash' => $verified['payloadHash'],
                    ':signature' => (string)$envelope['signature'],
                    ':imported' => $now,
                    ':created' => $now,
                ]);
            }
            $this->pdo->prepare(
                'UPDATE tbl_license_revocation_state
                    SET last_sequence=:sequence,last_nonce_hash=:nonce,updated_at=:updated
                  WHERE scope_key=:scope'
            )->execute([
                ':sequence' => $sequence,
                ':nonce' => $nonceHash,
                ':updated' => $now,
                ':scope' => $scopeKey,
            ]);
            // v1.3 §8.4: revocation imports also advance the clock anchors.
            $this->clock?->observe(null, true);
            $this->audit->record(null, 'license_revocation_imported', $scope, '', '', null, [
                'sequence' => $sequence,
                'licenseNos' => array_keys($licenseNos),
            ]);
            $this->pdo->commit();
            return [
                'sequence' => $sequence,
                'revokedCount' => count($licenseNos),
                'idempotent' => false,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e instanceof LicenseFailure
                ? $e
                : new LicenseFailure('E_REVOCATION_IMPORT_FAILED', $e->getMessage());
        }
    }

    public function isRevoked(LicenseScope $scope, string $licenseNo): bool
    {
        if ($licenseNo === '') {
            return false;
        }
        $st = $this->pdo->prepare(
            'SELECT 1 FROM tbl_license_revocations
              WHERE scope_key=:scope AND license_no=:license_no LIMIT 1'
        );
        $st->execute([':scope' => $scope->key(), ':license_no' => $licenseNo]);
        return (bool)$st->fetchColumn();
    }
}
