<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;

final class LicenseRentalService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly LicenseVerifier $verifier,
        private readonly LicenseRentalValidator $validator,
        private readonly FeatureCatalog $catalog,
        private readonly LicenseAuditService $audit,
        private readonly string $defaultDeviceId = ''
    ) {
    }

    public function store(array $envelope, LicenseScope $scope, string $requestedDeviceId = ''): array
    {
        $verified = $this->verifier->verify($envelope);
        $payload = $verified['payload'];
        $times = $this->validator->validate($payload, $scope, $this->catalog->version());
        $rentalDeviceId = trim((string)($payload['deviceId'] ?? ''));
        if ($rentalDeviceId !== '' && $requestedDeviceId !== ''
            && !hash_equals($rentalDeviceId, $requestedDeviceId)) {
            throw new LicenseFailure('E_RENTAL_DEVICE_MISMATCH', 'Rental device does not match this installation');
        }

        $scopeKey = $scope->key();
        $nonceHash = hash('sha256', (string)$payload['nonce']);
        $payloadJson = LicenseCanonicalizer::encode($payload);
        $now = gmdate('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            $this->ensureState($scopeKey, $now);
            $state = $this->lockState($scopeKey);
            $existing = $this->findByNonce($scopeKey, $nonceHash);
            if ($existing !== null) {
                if (!hash_equals((string)$existing['payload_hash'], $verified['payloadHash'])) {
                    throw new LicenseFailure('E_RENTAL_NONCE_CONFLICT', 'Rental nonce was reused with another payload');
                }
                $this->pdo->commit();
                return [
                    'rentalId' => (int)$existing['id'],
                    'sequence' => (int)$existing['sequence'],
                    'idempotent' => true,
                ];
            }

            $sequence = (int)$payload['sequence'];
            if ($sequence <= (int)$state['last_sequence']) {
                throw new LicenseFailure('E_RENTAL_SEQUENCE_STALE', 'Rental sequence is stale', [
                    'received' => $sequence,
                    'current' => (int)$state['last_sequence'],
                ]);
            }

            $this->pdo->prepare(
                'INSERT INTO tbl_license_rentals
                 (scope_key,deployment_mode,shop_code,installation_id,license_no,device_id,channel,
                  nonce_hash,sequence,key_id,catalog_version,payload_json,payload_hash,signature,
                  rental_issued_at,not_before,rental_expires_at,grace_days,server_time,received_at,created_at)
                 VALUES
                 (:scope,:mode,:shop,:installation,:license_no,:device_id,:channel,
                  :nonce_hash,:sequence,:key_id,:catalog_version,:payload_json,:payload_hash,:signature,
                  :issued,:not_before,:expires,:grace,:server_time,:received,:created)'
            )->execute([
                ':scope' => $scopeKey,
                ':mode' => $scope->deploymentMode,
                ':shop' => $scope->shopCode,
                ':installation' => $scope->installationId,
                ':license_no' => (string)$payload['licenseNo'],
                ':device_id' => $rentalDeviceId,
                ':channel' => (string)$payload['channel'],
                ':nonce_hash' => $nonceHash,
                ':sequence' => $sequence,
                ':key_id' => $verified['keyId'],
                ':catalog_version' => (int)$payload['catalogVersion'],
                ':payload_json' => $payloadJson,
                ':payload_hash' => $verified['payloadHash'],
                ':signature' => (string)$envelope['signature'],
                ':issued' => $times['rentalIssuedAt'],
                ':not_before' => $times['notBefore'],
                ':expires' => $times['rentalExpiresAt'],
                ':grace' => $times['graceDays'],
                ':server_time' => $times['serverTime'],
                ':received' => $now,
                ':created' => $now,
            ]);
            $rentalId = (int)$this->pdo->lastInsertId();
            $this->pdo->prepare(
                'UPDATE tbl_license_rental_state
                    SET last_sequence=:sequence,last_nonce_hash=:nonce,trusted_utc=:trusted,
                        max_seen_utc=:max_seen,last_server_time=:server_time,
                        last_expires_at=:expires,updated_at=:updated
                  WHERE scope_key=:scope'
            )->execute([
                ':sequence' => $sequence,
                ':nonce' => $nonceHash,
                ':trusted' => max((string)$state['trusted_utc'], $times['serverTime']),
                ':max_seen' => max($times['serverTime'], (string)$state['max_seen_utc']),
                ':server_time' => $times['serverTime'],
                ':expires' => $times['rentalExpiresAt'],
                ':updated' => $now,
                ':scope' => $scopeKey,
            ]);
            $this->audit->record(null, 'license_rental_stored', $scope, '', '', null, [
                'licenseNo' => (string)$payload['licenseNo'],
                'sequence' => $sequence,
                'expiresAt' => $times['rentalExpiresAt'],
            ]);
            $this->pdo->commit();
            return ['rentalId' => $rentalId, 'sequence' => $sequence, 'idempotent' => false];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e instanceof LicenseFailure
                ? $e
                : new LicenseFailure('E_RENTAL_STORE_FAILED', $e->getMessage());
        }
    }

    public function renew(
        VendorLicenseClientInterface $client,
        LicenseScope $scope,
        string $requestedDeviceId = ''
    ): array {
        $lockName = substr('lsf-rental:' . hash('sha256', $scope->key()), 0, 64);
        $lockStmt = $this->pdo->prepare('SELECT GET_LOCK(:name,0)');
        $lockStmt->execute([':name' => $lockName]);
        if ((int)$lockStmt->fetchColumn() !== 1) {
            throw new LicenseFailure('E_RENTAL_IN_FLIGHT', 'Another rental renewal is already running');
        }
        try {
            $deviceId = $requestedDeviceId !== '' ? $requestedDeviceId : $this->defaultDeviceId;
            $envelope = $client->fetchRental($scope, $deviceId);
            return $this->store($envelope, $scope, $deviceId);
        } finally {
            $this->pdo->prepare('SELECT RELEASE_LOCK(:name)')
                ->execute([':name' => $lockName]);
        }
    }

    public function current(LicenseScope $scope, string $requestedDeviceId = ''): ?array
    {
        $scopeKey = $scope->key();
        $st = $this->pdo->prepare(
            'SELECT * FROM tbl_license_rentals WHERE scope_key=:scope ORDER BY sequence DESC LIMIT 1'
        );
        $st->execute([':scope' => $scopeKey]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $payload = json_decode((string)$row['payload_json'], true);
        if (!is_array($payload)) {
            throw new LicenseFailure('E_RENTAL_CACHE_CORRUPT', 'Cached rental payload is invalid');
        }
        $deviceId = $requestedDeviceId !== '' ? $requestedDeviceId : $this->defaultDeviceId;
        if ((string)$row['device_id'] !== '' && $deviceId !== ''
            && !hash_equals((string)$row['device_id'], $deviceId)) {
            return null;
        }

        $now = $this->trustedNow($scopeKey);
        $notBefore = (string)$row['not_before'];
        $expires = (string)$row['rental_expires_at'];
        $graceEnd = gmdate('Y-m-d H:i:s', strtotime($expires) + max(0, (int)$row['grace_days']) * 86400);
        if ($now < $notBefore) {
            $leaseStatus = 'pending';
        } elseif ($now <= $expires) {
            $leaseStatus = 'active';
        } elseif ($now <= $graceEnd) {
            $leaseStatus = 'grace';
        } else {
            $leaseStatus = 'expired';
        }

        $entitlements = [];
        foreach ((array)($payload['entitlements'] ?? []) as $item) {
            if (!is_array($item) || !is_string($item['code'] ?? null)) {
                continue;
            }
            $status = $leaseStatus;
            $until = $item['validUntil'] ?? null;
            if (is_string($until) && $until !== '' && strtotime($until) < strtotime($now)) {
                $status = 'expired';
            }
            if (in_array($item['status'] ?? '', ['revoked', 'suspended'], true)) {
                $status = (string)$item['status'];
            }
            $entitlements[(string)$item['code']] = [
                'status' => $status,
                'quantity' => max(0, (int)($item['quantity'] ?? 0)),
                'validUntil' => is_string($until) && $until !== '' ? $until : null,
                'sourceSequence' => (int)$row['sequence'],
            ];
        }

        return [
            'status' => $leaseStatus,
            'licenseNo' => (string)$row['license_no'],
            'sequence' => (int)$row['sequence'],
            'serverTime' => $now,
            'issuedAt' => (string)$row['rental_issued_at'],
            'notBefore' => $notBefore,
            'expiresAt' => $expires,
            'graceUntil' => $graceEnd,
            'deviceId' => (string)$row['device_id'],
            'channel' => (string)$row['channel'],
            'entitlements' => $entitlements,
            'devices' => array_values((array)($payload['devices'] ?? [])),
        ];
    }

    private function ensureState(string $scopeKey, string $now): void
    {
        $this->pdo->prepare(
            'INSERT IGNORE INTO tbl_license_rental_state
             (scope_key,last_sequence,last_nonce_hash,trusted_utc,max_seen_utc,
              last_server_time,last_expires_at,updated_at)
             VALUES (:scope,0,\'\',:now,:now,:now,:now,:now)'
        )->execute([':scope' => $scopeKey, ':now' => $now]);
    }

    private function lockState(string $scopeKey): array
    {
        $st = $this->pdo->prepare(
            'SELECT * FROM tbl_license_rental_state WHERE scope_key=:scope FOR UPDATE'
        );
        $st->execute([':scope' => $scopeKey]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new LicenseFailure('E_RENTAL_STATE_MISSING', 'Rental state row is missing');
        }
        return $row;
    }

    private function findByNonce(string $scopeKey, string $nonceHash): ?array
    {
        $st = $this->pdo->prepare(
            'SELECT * FROM tbl_license_rentals
              WHERE scope_key=:scope AND nonce_hash=:nonce LIMIT 1 FOR UPDATE'
        );
        $st->execute([':scope' => $scopeKey, ':nonce' => $nonceHash]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function trustedNow(string $scopeKey): string
    {
        $now = gmdate('Y-m-d H:i:s');
        $st = $this->pdo->prepare(
            'SELECT trusted_utc,max_seen_utc FROM tbl_license_rental_state WHERE scope_key=:scope'
        );
        $st->execute([':scope' => $scopeKey]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $now;
        }
        $effective = max($now, (string)$row['trusted_utc']);
        if ($effective > (string)$row['max_seen_utc'] || $now < (string)$row['trusted_utc']) {
            $this->pdo->prepare(
                'UPDATE tbl_license_rental_state
                    SET trusted_utc=:trusted,max_seen_utc=:max_seen,updated_at=:updated
                  WHERE scope_key=:scope'
            )->execute([
                ':trusted' => $effective,
                ':max_seen' => max($effective, (string)$row['max_seen_utc']),
                ':updated' => $now,
                ':scope' => $scopeKey,
            ]);
        }
        return $effective;
    }
}
