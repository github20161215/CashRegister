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
            $seat = $this->latestSeatEntitlement($scope, $entitlementCode);
            if ($seat === null) {
                throw new LicenseFailure('E_LICENSE_SEAT_MISSING', 'Seat entitlement not found');
            }
            $deviceShop = trim((string)($device['shopCode'] ?? ''));
            if ($deviceShop === '') {
                $deviceShop = $scope->shopCode;
            }
            $licenseShop = trim((string)($seat['license_shop_code'] ?? ''));
            if ($deviceShop === '') {
                $deviceShop = $licenseShop;
            }
            if ($scope->shopCode !== '' && $deviceShop !== $scope->shopCode) {
                throw new LicenseFailure('E_LICENSE_SCOPE_SHOP', 'Device shop does not match license scope');
            }
            if ($licenseShop !== '' && $deviceShop !== $licenseShop) {
                throw new LicenseFailure('E_LICENSE_SCOPE_SHOP', 'Device shop does not match licensed shop');
            }
            $registered = $registry->upsert(
                $deviceShop,
                (string)($device['deviceType'] ?? ''),
                (string)($device['deviceCode'] ?? ''),
                (string)($device['deviceName'] ?? ''),
                (array)($device['fingerprintVector'] ?? []),
                isset($device['fingerprintHash']) ? (string)$device['fingerprintHash'] : null
            );
            $registeredId = (int)$registered['id'];

            $historical = $this->historicalAssignment(
                $seat,
                $registeredId,
                $entitlementCode,
                true
            );
            if ($historical !== null) {
                $this->pdo->commit();
                return $historical;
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
                $activeCount = $this->activeSeatCount($seat, $entitlementCode);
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

            if ($this->activeSeatCount($seat, $entitlementCode) >= (int)$seat['quantity']) {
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
            $scopeWhere = $scope->deploymentMode === 'cloud'
                ? 'l.shop_code=:scope_shop'
                : 'l.installation_id=:scope_installation';
            $st = $this->pdo->prepare(
                "SELECT a.* FROM tbl_license_device_assignments a
                   JOIN tbl_licenses l ON l.id=a.license_id
                  WHERE a.id=:id AND l.deployment_mode=:mode AND {$scopeWhere}
                  FOR UPDATE"
            );
            $params = [
                ':id' => $assignmentId,
                ':mode' => $scope->deploymentMode,
            ];
            $params[$scope->deploymentMode === 'cloud' ? ':scope_shop' : ':scope_installation'] =
                $scope->deploymentMode === 'cloud' ? $scope->shopCode : $scope->installationId;
            $st->execute($params);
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
        $sql = "SELECT e.*,l.license_no,l.deployment_mode,l.shop_code AS license_shop_code,l.installation_id
                  FROM tbl_license_entitlements e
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

    private function activeSeatCount(array $seat, string $entitlementCode): int
    {
        $scopeWhere = (string)$seat['deployment_mode'] === 'cloud'
            ? 'l.shop_code=:scope_shop'
            : 'l.installation_id=:scope_installation';
        $count = $this->pdo->prepare(
            "SELECT COUNT(*) FROM tbl_license_device_assignments a
               JOIN tbl_license_entitlements e ON e.id=a.entitlement_id
               JOIN tbl_licenses l ON l.id=e.license_id
              WHERE a.status='active'
                AND e.entitlement_code=:code
                AND l.license_no=:license_no
                AND l.deployment_mode=:mode
                AND {$scopeWhere}"
        );
        $params = [
            ':code' => $entitlementCode,
            ':license_no' => (string)$seat['license_no'],
            ':mode' => (string)$seat['deployment_mode'],
        ];
        $params[(string)$seat['deployment_mode'] === 'cloud' ? ':scope_shop' : ':scope_installation'] =
            (string)$seat['deployment_mode'] === 'cloud'
                ? (string)($seat['license_shop_code'] ?? '')
                : (string)($seat['installation_id'] ?? '');
        $count->execute($params);
        return (int)$count->fetchColumn();
    }

    private function historicalAssignment(
        array $seat,
        int $registeredDeviceId,
        string $entitlementCode,
        bool $activeOnly
    ): ?array {
        $scopeWhere = (string)$seat['deployment_mode'] === 'cloud'
            ? 'l.shop_code=:scope_shop'
            : 'l.installation_id=:scope_installation';
        $sql = "SELECT a.* FROM tbl_license_device_assignments a
                  JOIN tbl_license_entitlements e ON e.id=a.entitlement_id
                  JOIN tbl_licenses l ON l.id=e.license_id
                 WHERE a.registered_device_id=:device
                   AND e.entitlement_code=:code
                   AND l.license_no=:license_no
                   AND l.deployment_mode=:mode
                   AND {$scopeWhere}";
        if ($activeOnly) {
            $sql .= " AND a.status='active'";
        }
        $sql .= ' ORDER BY a.id DESC LIMIT 1 FOR UPDATE';
        $st = $this->pdo->prepare($sql);
        $params = [
            ':device' => $registeredDeviceId,
            ':code' => $entitlementCode,
            ':license_no' => (string)$seat['license_no'],
            ':mode' => (string)$seat['deployment_mode'],
        ];
        $params[(string)$seat['deployment_mode'] === 'cloud' ? ':scope_shop' : ':scope_installation'] =
            (string)$seat['deployment_mode'] === 'cloud'
                ? (string)($seat['license_shop_code'] ?? '')
                : (string)($seat['installation_id'] ?? '');
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}
