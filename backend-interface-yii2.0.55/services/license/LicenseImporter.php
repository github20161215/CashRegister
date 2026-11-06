<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;
use PDOException;

final class LicenseImporter
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly LicenseVerifier $verifier,
        private readonly LicensePayloadValidator $validator,
        private readonly FeatureCatalog $catalog,
        private readonly DeviceFingerprintVerifier $fingerprints,
        private readonly ?LicenseClock $clock = null
    ) {
    }

    public function import(
        array $envelope,
        LicenseScope $scope,
        array $currentFingerprintComponents = []
    ): array {
        $verified = $this->verifier->verify($envelope);
        $payload = $verified['payload'];
        $this->validator->validate($payload, $this->catalog->version());

        if ((string)$payload['deploymentMode'] !== $scope->deploymentMode) {
            throw new LicenseFailure('E_LICENSE_DEPLOYMENT_MODE', 'License deployment mode mismatch');
        }
        if ($scope->deploymentMode === 'cloud' && (string)($payload['shopCode'] ?? '') !== $scope->shopCode) {
            throw new LicenseFailure('E_LICENSE_SHOP_MISMATCH', 'License shop does not match scope');
        }
        if ($scope->deploymentMode === 'offline') {
            if ((string)($payload['installationId'] ?? '') !== $scope->installationId) {
                throw new LicenseFailure('E_LICENSE_INSTALLATION_MISMATCH', 'License installation does not match scope');
            }
            $fingerprint = $payload['hardwareFingerprint'] ?? null;
            if (!is_array($fingerprint) || !$this->fingerprints->verify($currentFingerprintComponents, $fingerprint)) {
                throw new LicenseFailure('E_LICENSE_FINGERPRINT_MISMATCH', 'License hardware fingerprint mismatch');
            }
        }

        $licenseNo = (string)$payload['licenseNo'];
        $sequence = (int)$payload['sequence'];
        $payloadJson = LicenseCanonicalizer::encode($payload);
        $now = gmdate('Y-m-d H:i:s');
        $issuedAt = $this->issuedAt($payload);

        $this->pdo->beginTransaction();
        try {
            // Trial/base/entitlement/renewal imports all advance the monotonic
            // clock; a license issued "in the future" flags an anomaly but is
            // still recorded so a vendor clock-sync can correct the host time.
            $this->clock?->observe($issuedAt, true);
            $existing = $this->findExisting($licenseNo, $sequence, $scope);
            if ($existing !== null) {
                if (!hash_equals((string)$existing['payload_hash'], $verified['payloadHash'])) {
                    throw new LicenseFailure('E_LICENSE_SEQUENCE_CONFLICT', 'License sequence has different payload');
                }
                $this->pdo->commit();
                return [
                    'licenseId' => (int)$existing['id'],
                    'licenseNo' => $licenseNo,
                    'sequence' => $sequence,
                    'idempotent' => true,
                ];
            }
            $seqStmt = $this->pdo->prepare(
                'SELECT COALESCE(MAX(sequence),0) FROM tbl_licenses
                  WHERE license_no=:license_no AND deployment_mode=:mode
                    AND shop_code=:shop AND installation_id=:installation'
            );
            $seqStmt->execute([
                ':license_no' => $licenseNo,
                ':mode' => $scope->deploymentMode,
                ':shop' => $scope->shopCode,
                ':installation' => $scope->installationId,
            ]);
            $latestSequence = (int)$seqStmt->fetchColumn();
            if ($sequence < $latestSequence) {
                throw new LicenseFailure('E_LICENSE_SEQUENCE_STALE', 'License sequence is older than the active history', [
                    'received' => $sequence,
                    'current' => $latestSequence,
                ]);
            }

            $base = $this->findEntitlement($payload, $payload['software']['licenseType'] === 'trial'
                ? 'base.trial'
                : 'base.lifetime');
            $validFrom = $this->dateTimeOrNow($base['validFrom'] ?? ($payload['issuedAt'] ?? null));
            $validUntil = $this->dateTimeOrNull($base['validUntil'] ?? null);
            $this->pdo->prepare(
                'INSERT INTO tbl_licenses
                 (license_no,deployment_mode,tenant_type,shop_code,installation_id,customer_name,
                  status,perpetual,software_upgrade_mode,valid_from,valid_until,grace_days,
                  sequence,key_id,catalog_version,payload_json,payload_hash,signature,imported_at,
                  created_at,updated_at)
                 VALUES
                 (:license_no,:deployment_mode,:tenant_type,:shop_code,:installation_id,:customer_name,
                  :status,:perpetual,:software_upgrade_mode,:valid_from,:valid_until,:grace_days,
                  :sequence,:key_id,:catalog_version,:payload_json,:payload_hash,:signature,:imported_at,
                  :created_at,:updated_at)'
            )->execute([
                ':license_no' => $licenseNo,
                ':deployment_mode' => $scope->deploymentMode,
                ':tenant_type' => $scope->deploymentMode === 'cloud' ? 'shop' : 'installation',
                ':shop_code' => (string)($payload['shopCode'] ?? ''),
                ':installation_id' => (string)($payload['installationId'] ?? ''),
                ':customer_name' => (string)($payload['customerName'] ?? ''),
                ':status' => (string)($payload['status'] ?? 'active'),
                ':perpetual' => $base['code'] === 'base.lifetime' ? 1 : 0,
                ':software_upgrade_mode' => (string)($payload['software']['upgradeMode'] ?? 'lifetime'),
                ':valid_from' => $validFrom,
                ':valid_until' => $validUntil,
                ':grace_days' => max(0, (int)($payload['graceDays'] ?? 0)),
                ':sequence' => $sequence,
                ':key_id' => $verified['keyId'],
                ':catalog_version' => (int)$payload['catalogVersion'],
                ':payload_json' => $payloadJson,
                ':payload_hash' => $verified['payloadHash'],
                ':signature' => (string)$envelope['signature'],
                ':imported_at' => $now,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $licenseId = (int)$this->pdo->lastInsertId();
            $this->insertEntitlements($licenseId, $payload['entitlements'], $sequence, $now);
            if ($payload['software']['licenseType'] === 'trial' && $scope->deploymentMode === 'offline') {
                $fingerprintHash = hash('sha256', LicenseCanonicalizer::encode($currentFingerprintComponents));
                $this->pdo->prepare(
                    'INSERT IGNORE INTO tbl_license_trial_observations
                     (installation_id,fingerprint_hash,trial_license_no,first_seen_at,last_seen_at,
                      observed_sequence,created_at)
                     VALUES (:installation_id,:fingerprint_hash,:license_no,:seen_at,:seen_at,
                             :sequence,:created_at)'
                )->execute([
                    ':installation_id' => $scope->installationId,
                    ':fingerprint_hash' => $fingerprintHash,
                    ':license_no' => $licenseNo,
                    ':seen_at' => $now,
                    ':sequence' => $sequence,
                    ':created_at' => $now,
                ]);
            }
            (new LicenseAuditService($this->pdo))->record(
                $licenseId, 'license_import', $scope, '', '',
                null,
                ['licenseNo' => $licenseNo, 'sequence' => $sequence, 'catalogVersion' => $payload['catalogVersion']]
            );
            $this->pdo->commit();

            return [
                'licenseId' => $licenseId,
                'licenseNo' => $licenseNo,
                'sequence' => $sequence,
                'idempotent' => false,
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof LicenseFailure) {
                throw $e;
            }
            if ($e instanceof PDOException && (string)$e->getCode() === '23000') {
                throw new LicenseFailure('E_LICENSE_SEQUENCE_CONFLICT', 'License or sequence already exists');
            }
            throw new LicenseFailure('E_LICENSE_IMPORT_FAILED', $e->getMessage());
        }
    }

    private function findExisting(string $licenseNo, int $sequence, LicenseScope $scope): ?array
    {
        $where = $scope->deploymentMode === 'cloud'
            ? 'shop_code=:scope_shop'
            : 'installation_id=:scope_installation';
        $st = $this->pdo->prepare(
            "SELECT id,payload_hash FROM tbl_licenses
              WHERE license_no=:n AND sequence=:s AND deployment_mode=:mode AND {$where}
              LIMIT 1 FOR UPDATE"
        );
        $params = [
            ':n' => $licenseNo,
            ':s' => $sequence,
            ':mode' => $scope->deploymentMode,
        ];
        $params[$scope->deploymentMode === 'cloud' ? ':scope_shop' : ':scope_installation'] =
            $scope->deploymentMode === 'cloud' ? $scope->shopCode : $scope->installationId;
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function findEntitlement(array $payload, string $code): array
    {
        foreach ($payload['entitlements'] as $entitlement) {
            if (($entitlement['code'] ?? '') === $code) {
                return $entitlement;
            }
        }
        throw new LicenseFailure('E_LICENSE_BASE_MISSING', 'Base entitlement missing');
    }

    private function insertEntitlements(int $licenseId, array $entitlements, int $sequence, string $now): void
    {
        $sql = 'INSERT INTO tbl_license_entitlements
            (license_id,entitlement_code,billing_mode,quantity,valid_from,valid_until,status,
             source_sequence,config_json,created_at,updated_at)
            VALUES (:license_id,:code,:billing_mode,:quantity,:valid_from,:valid_until,:status,
                    :sequence,:config_json,:created_at,:updated_at)';
        $st = $this->pdo->prepare($sql);
        foreach ($entitlements as $item) {
            $st->execute([
                ':license_id' => $licenseId,
                ':code' => (string)$item['code'],
                ':billing_mode' => (string)($item['billingMode'] ?? ''),
                ':quantity' => max(0, (int)($item['quantity'] ?? 1)),
                ':valid_from' => $this->dateTimeOrNull($item['validFrom'] ?? null),
                ':valid_until' => $this->dateTimeOrNull($item['validUntil'] ?? null),
                ':status' => (string)($item['status'] ?? 'active'),
                ':sequence' => $sequence,
                ':config_json' => isset($item['config'])
                    ? json_encode($item['config'], JSON_UNESCAPED_UNICODE)
                    : null,
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        }
    }

    private function dateTimeOrNull(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            // Date-only values are UTC midnight; explicit offsets are honoured
            // and normalised to UTC (v1.3 §8.4 "统一使用 UTC").
            $date = (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            throw new LicenseFailure('E_LICENSE_DATE_INVALID', 'Invalid entitlement date');
        }
        return $date->format('Y-m-d H:i:s');
    }

    private function dateTimeOrNow(mixed $value): string
    {
        return $this->dateTimeOrNull($value) ?? gmdate('Y-m-d H:i:s');
    }

    private function issuedAt(array $payload): ?\DateTimeImmutable
    {
        $value = $payload['issuedAt'] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
    }
}
