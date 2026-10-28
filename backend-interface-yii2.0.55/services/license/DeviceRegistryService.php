<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;

final class DeviceRegistryService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function upsert(
        string $shopCode,
        string $deviceType,
        string $deviceCode,
        string $deviceName = '',
        array $fingerprintVector = [],
        ?string $fingerprintHash = null
    ): array {
        if (!in_array($deviceType, ['cashier', 'tablet', 'kds'], true)) {
            throw new LicenseFailure('E_DEVICE_TYPE_INVALID', 'Unsupported device type');
        }
        if ($shopCode === '' || $deviceCode === '') {
            throw new LicenseFailure('E_DEVICE_IDENTITY_MISSING', 'shopCode and deviceCode are required');
        }

        $st = $this->pdo->prepare(
            'SELECT * FROM tbl_registered_devices
              WHERE shop_code=:shop AND device_type=:type AND device_code=:code LIMIT 1 FOR UPDATE'
        );
        $st->execute([':shop' => $shopCode, ':type' => $deviceType, ':code' => $deviceCode]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $now = date('Y-m-d H:i:s');

        if ($fingerprintHash !== null && $fingerprintHash !== '') {
            $duplicate = $this->pdo->prepare(
                'SELECT id FROM tbl_registered_devices
                  WHERE shop_code=:shop AND device_type=:type
                    AND device_fingerprint_hash=:hash
                    AND device_code<>:code LIMIT 1'
            );
            $duplicate->execute([
                ':shop' => $shopCode,
                ':type' => $deviceType,
                ':hash' => $fingerprintHash,
                ':code' => $deviceCode,
            ]);
            if ($duplicate->fetchColumn() !== false) {
                throw new LicenseFailure('E_DEVICE_FINGERPRINT_CONFLICT', 'Fingerprint belongs to another device');
            }
        }

        $fingerprintJson = $fingerprintVector !== []
            ? json_encode($fingerprintVector, JSON_UNESCAPED_UNICODE)
            : null;
        if ($row !== false && $row !== null) {
            $this->pdo->prepare(
                'UPDATE tbl_registered_devices
                    SET device_name=:name,
                        device_fingerprint_vector=COALESCE(:vector,device_fingerprint_vector),
                        device_fingerprint_hash=COALESCE(:hash,device_fingerprint_hash),
                        last_seen_at=:seen,updated_at=:updated
                  WHERE id=:id'
            )->execute([
                ':name' => $deviceName !== '' ? $deviceName : (string)$row['device_name'],
                ':vector' => $fingerprintJson,
                ':hash' => $fingerprintHash,
                ':seen' => $now,
                ':updated' => $now,
                ':id' => (int)$row['id'],
            ]);
            $id = (int)$row['id'];
        } else {
            $this->pdo->prepare(
                'INSERT INTO tbl_registered_devices
                 (shop_code,device_type,device_code,device_fingerprint_vector,
                  device_fingerprint_hash,device_name,status,first_seen_at,last_seen_at,
                  created_at,updated_at)
                 VALUES (:shop,:type,:code,:vector,:hash,:name,\'active\',:seen,:seen,
                         :created,:updated)'
            )->execute([
                ':shop' => $shopCode,
                ':type' => $deviceType,
                ':code' => $deviceCode,
                ':vector' => $fingerprintJson,
                ':hash' => $fingerprintHash,
                ':name' => $deviceName,
                ':seen' => $now,
                ':created' => $now,
                ':updated' => $now,
            ]);
            $id = (int)$this->pdo->lastInsertId();
        }

        $fresh = $this->pdo->prepare('SELECT * FROM tbl_registered_devices WHERE id=:id');
        $fresh->execute([':id' => $id]);
        return $fresh->fetch(PDO::FETCH_ASSOC) ?: [];
    }
}
