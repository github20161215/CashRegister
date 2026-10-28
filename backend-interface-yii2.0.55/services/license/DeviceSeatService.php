<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;

final class DeviceSeatService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly LicenseAuditService $audit
    ) {
    }

    public function enroll(
        LicenseScope $scope,
        string $entitlementCode,
        array $device
    ): array {
        if (!in_array($entitlementCode, ['tablet_seat', 'kds_seat'], true)) {
            throw new LicenseFailure('E_LICENSE_SEAT_TYPE', 'Unsupported seat entitlement');
        }
        $registry = new DeviceRegistryService($this->pdo);

        $this->pdo->beginTransaction();
        try {
            $registered = $registry->upsert(
                (string)($device['shopCode'] ?? $scope->shopCode),
                (string)($device['deviceType'] ?? ''),
                (string)($device['deviceCode'] ?? ''),
                (string)($device['deviceName'] ?? ''),
                (array)($device['fingerprintVector'] ?? []),
                isset($device['fingerprintHash']) ? (string)$device['fingerprintHash'] : null
            );
            $registeredId = (int)$registered['id'];
            $seat = $this->latestSeatEntitlement($scope, $entitlementCode);
            if ($seat === null) {
                throw new LicenseFailure('E_LICENSE_SEAT_MISSING', 'Seat entitlement not found');
            }

            $existing = $this->pdo->prepare(
                'SELECT * FROM tbl_license_device_assignments
                  WHERE license_id=:license AND entitlement_id=:entitlement
                    AND registered_device_id=:device LIMIT 1'
            );
            $existing->execute([
                ':license' => (int)$seat['license_id'],
                ':entitlement' => (int)$seat['id'],
                ':device' => $registeredId,
            ]);
            $assignment = $existing->fetch(PDO::FETCH_ASSOC);
            if ($assignment !== false && $assignment !== null) {
                if ($assignment['status'] === 'active') {
                    $this->pdo->commit();
                    return $assignment;
                }
                $activeCount = $this->activeSeatCount((int)$seat['id']);
                if ($activeCount >= (int)$seat['quantity']) {
                    throw new LicenseFailure('E_LICENSE_SEAT_EXCEEDED', 'All device seats are in use');
                }
                $this->pdo->prepare(
                    "UPDATE tbl_license_device_assignments
                        SET status='active',released_at=NULL,updated_at=:now
                      WHERE id=:id"
                )->execute([':now' => date('Y-m-d H:i:s'), ':id' => (int)$assignment['id']]);
                $assignment['status'] = 'active';
                $this->pdo->commit();
                return $assignment;
            }

            if ($this->activeSeatCount((int)$seat['id']) >= (int)$seat['quantity']) {
                throw new LicenseFailure('E_LICENSE_SEAT_EXCEEDED', 'All device seats are in use');
            }
            $now = date('Y-m-d H:i:s');
            $this->pdo->prepare(
                "INSERT INTO tbl_license_device_assignments
                 (license_id,entitlement_id,registered_device_id,status,activated_at,created_at,updated_at)
                 VALUES (:license,:entitlement,:device,'active',:activated,:created,:updated)"
            )->execute([
                ':license' => (int)$seat['license_id'],
                ':entitlement' => (int)$seat['id'],
                ':device' => $registeredId,
                ':activated' => $now,
                ':created' => $now,
                ':updated' => $now,
            ]);
            $assignmentId = (int)$this->pdo->lastInsertId();
            $this->audit->record(
                (int)$seat['license_id'], 'device_seat_enrolled', $scope,
                (string)($device['fingerprintHash'] ?? ''), (string)($device['operatorNo'] ?? ''),
                null, ['assignmentId' => $assignmentId, 'deviceId' => $registeredId]
            );
            $this->pdo->commit();
            return [
                'id' => $assignmentId,
                'license_id' => (int)$seat['license_id'],
                'entitlement_id' => (int)$seat['id'],
                'registered_device_id' => $registeredId,
                'status' => 'active',
            ];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e instanceof LicenseFailure
                ? $e
                : new LicenseFailure('E_LICENSE_SEAT_FAILED', $e->getMessage());
        }
    }

    public function release(LicenseScope $scope, int $assignmentId, string $operatorNo = ''): void
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare(
                'SELECT * FROM tbl_license_device_assignments WHERE id=:id FOR UPDATE'
            );
            $st->execute([':id' => $assignmentId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new LicenseFailure('E_LICENSE_SEAT_NOT_FOUND', 'Seat assignment not found');
            }
            if ($row['status'] !== 'released') {
                $this->pdo->prepare(
                    "UPDATE tbl_license_device_assignments
                        SET status='released',released_at=:now,updated_at=:now
                      WHERE id=:id"
                )->execute([':now' => date('Y-m-d H:i:s'), ':id' => $assignmentId]);
                $this->audit->record(
                    (int)$row['license_id'], 'device_seat_released', $scope,
                    '', $operatorNo, $row, null
                );
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e instanceof LicenseFailure
                ? $e
                : new LicenseFailure('E_LICENSE_SEAT_FAILED', $e->getMessage());
        }
    }

    private function latestSeatEntitlement(LicenseScope $scope, string $code): ?array
    {
        $where = $scope->deploymentMode === 'cloud'
            ? 'l.shop_code=:scope_shop'
            : 'l.installation_id=:scope_installation';
        $sql = "SELECT e.* FROM tbl_license_entitlements e
                  JOIN tbl_licenses l ON l.id=e.license_id
                 WHERE l.deployment_mode=:mode AND l.status IN ('active','grace')
                   AND {$where} AND e.entitlement_code=:code
                   AND e.status IN ('active','grace')
                 ORDER BY e.source_sequence DESC,e.id DESC
                 LIMIT 1 FOR UPDATE";
        $st = $this->pdo->prepare($sql);
        $params = [
            ':mode' => $scope->deploymentMode,
            ':code' => $code,
        ];
        $params[$scope->deploymentMode === 'cloud' ? ':scope_shop' : ':scope_installation'] =
            $scope->deploymentMode === 'cloud' ? $scope->shopCode : $scope->installationId;
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function activeSeatCount(int $entitlementId): int
    {
        $count = $this->pdo->prepare(
            "SELECT COUNT(*) FROM tbl_license_device_assignments
              WHERE entitlement_id=:entitlement AND status='active'"
        );
        $count->execute([':entitlement' => $entitlementId]);
        return (int)$count->fetchColumn();
    }
}
