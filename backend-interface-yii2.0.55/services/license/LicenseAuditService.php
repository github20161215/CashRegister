<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;

final class LicenseAuditService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function record(
        ?int $licenseId,
        string $eventType,
        LicenseScope $scope,
        string $machineCode = '',
        string $operatorNo = '',
        ?array $before = null,
        ?array $after = null,
        string $errorCode = ''
    ): void {
        $sql = 'INSERT INTO tbl_license_audits
            (license_id,event_type,shop_code,machine_code,operator_no,
             before_json,after_json,error_code,created_at)
            VALUES (:license_id,:event_type,:shop_code,:machine_code,:operator_no,
                    :before_json,:after_json,:error_code,:created_at)';
        $this->pdo->prepare($sql)->execute([
            ':license_id' => $licenseId,
            ':event_type' => $eventType,
            ':shop_code' => $scope->shopCode,
            ':machine_code' => $machineCode,
            ':operator_no' => $operatorNo,
            ':before_json' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
            ':after_json' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
            ':error_code' => $errorCode,
            ':created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}
