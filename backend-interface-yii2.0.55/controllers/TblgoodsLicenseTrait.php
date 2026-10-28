<?php

declare(strict_types=1);

namespace app\controllers;

use app\services\license\DatabaseLicenseProvider;
use app\services\license\CurlVendorLicenseClient;
use app\services\license\DeviceFingerprintVerifier;
use app\services\license\DeviceSeatService;
use app\services\license\FeatureCatalog;
use app\services\license\LicenseAuditService;
use app\services\license\LicenseFailure;
use app\services\license\LicenseImporter;
use app\services\license\LicensePayloadValidator;
use app\services\license\LicenseRentalService;
use app\services\license\LicenseRentalValidator;
use app\services\license\LicenseRevocationService;
use app\services\license\LicenseScope;
use app\services\license\LicenseVerifier;

trait TblgoodsLicenseTrait
{
    public function actionLicenseSummary()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $provider = $this->licenseProvider();
            return $this->bossOk($provider->getSnapshot($this->licenseScope()));
        } catch (LicenseFailure $e) {
            return $this->licenseFailureResponse($e);
        } catch (\Throwable $e) {
            return $this->bossFail('授权状态读取失败：' . $e->getMessage(), 500);
        }
    }

    public function actionLicenseImport()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = $this->licenseJsonBody();
        $license = $data['license'] ?? null;
        if (is_string($license)) {
            $license = json_decode($license, true);
        }
        if (!is_array($license)) {
            return $this->bossFail('许可证内容必须是 JSON 对象', 400, [
                'errorCode' => 'E_LICENSE_PAYLOAD_INVALID',
            ]);
        }
        $components = $data['hardwareFingerprintComponents']
            ?? $this->licenseConfig()['hardwareFingerprintComponents']
            ?? [];
        if (!is_array($components)) {
            return $this->bossFail('硬件指纹格式错误', 400, [
                'errorCode' => 'E_LICENSE_FINGERPRINT_INVALID',
            ]);
        }

        try {
            $config = $this->licenseConfig();
            if (($license['payload']['documentType'] ?? '') === 'revocation') {
                $result = (new LicenseRevocationService(
                    \Yii::$app->db->getMasterPdo(),
                    new LicenseVerifier((array)$config['publicKeys']),
                    new LicenseAuditService(\Yii::$app->db->getMasterPdo())
                ))->import($license, $this->licenseScope());
                return $this->bossOk(
                    $result,
                    $result['idempotent'] ? '吊销清单已存在' : '吊销清单导入成功'
                );
            }
            $catalog = $this->licenseCatalog($config);
            $imported = (new LicenseImporter(
                \Yii::$app->db->getMasterPdo(),
                new LicenseVerifier((array)$config['publicKeys']),
                new LicensePayloadValidator(),
                $catalog,
                new DeviceFingerprintVerifier()
            ))->import($license, $this->licenseScope(), $components);
            return $this->bossOk($imported, $imported['idempotent'] ? '许可证已存在，无需重复导入' : '许可证导入成功');
        } catch (LicenseFailure $e) {
            return $this->licenseFailureResponse($e);
        } catch (\Throwable $e) {
            return $this->bossFail('许可证导入失败：' . $e->getMessage(), 500);
        }
    }

    public function actionLicenseDiagnostics()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $config = $this->licenseConfig();
            $scope = $this->licenseScope();
            $snapshot = $this->licenseProvider()->getSnapshot($scope);
            $pdo = \Yii::$app->db->getMasterPdo();
            $used = [];
            foreach (['tablet_seat', 'kds_seat'] as $code) {
                $st = $pdo->prepare(
                    "SELECT COUNT(*) FROM tbl_license_device_assignments a
                       JOIN tbl_license_entitlements e ON e.id=a.entitlement_id
                      WHERE e.entitlement_code=:code AND a.status='active'"
                );
                $st->execute([':code' => $code]);
                $used[$code] = (int)$st->fetchColumn();
            }
            $deviceStmt = $pdo->prepare(
                "SELECT d.id,d.device_type,d.device_code,d.device_name,d.status,
                        a.id AS assignment_id,
                        d.last_seen_at,e.entitlement_code,a.status AS assignment_status
                   FROM tbl_registered_devices d
                   LEFT JOIN tbl_license_device_assignments a
                     ON a.registered_device_id=d.id AND a.status='active'
                   LEFT JOIN tbl_license_entitlements e ON e.id=a.entitlement_id
                  WHERE d.shop_code=:shop
                  ORDER BY d.device_type,d.id
                  LIMIT 200"
            );
            $deviceStmt->execute([':shop' => $scope->shopCode]);
            $devices = array_map(static function (array $row): array {
                return [
                    'id' => (int)$row['id'],
                    'type' => (string)$row['device_type'],
                    'code' => (string)$row['device_code'],
                    'name' => (string)$row['device_name'],
                    'status' => (string)$row['status'],
                    'lastSeenAt' => $row['last_seen_at'],
                    'assignmentId' => (int)($row['assignment_id'] ?? 0),
                    'entitlementCode' => $row['entitlement_code'],
                    'assignmentStatus' => $row['assignment_status'],
                ];
            }, $deviceStmt->fetchAll(\PDO::FETCH_ASSOC));
            return $this->bossOk([
                'deploymentMode' => (string)$config['deploymentMode'],
                'installationId' => (string)$config['installationId'],
                'hardwareFingerprintComponents' => (array)$config['hardwareFingerprintComponents'],
                'scope' => $scope->key(),
                'snapshot' => $snapshot,
                'usedSeats' => $used,
                'devices' => $devices,
                'enforcementEnabled' => (bool)$config['enforcement'],
            ]);
        } catch (LicenseFailure $e) {
            return $this->licenseFailureResponse($e);
        }
    }

    public function actionLicenseRequestCode()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $config = $this->licenseConfig();
        $data = $this->licenseJsonBody();
        $components = $data['hardwareFingerprintComponents']
            ?? $config['hardwareFingerprintComponents']
            ?? [];
        if (!is_array($components) || $components === []) {
            return $this->bossFail('缺少硬件指纹组件', 400, [
                'errorCode' => 'E_LICENSE_FINGERPRINT_INVALID',
            ]);
        }
        $payload = [
            'installationId' => (string)$config['installationId'],
            'deploymentMode' => (string)$config['deploymentMode'],
            'catalogVersion' => $this->licenseCatalog($config)->version(),
            'hardwareFingerprint' => [
                'version' => 1,
                'algorithm' => 'sha256',
                'matchMin' => 2,
                'components' => $components,
            ],
            'requestedAt' => date(DATE_ATOM),
        ];
        return $this->bossOk([
            'requestCode' => base64_encode(json_encode($payload, JSON_UNESCAPED_UNICODE)),
            'payload' => $payload,
        ]);
    }

    public function actionLicenseDeviceEnable()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = $this->licenseJsonBody();
        try {
            $result = $this->licenseProvider()->enrollDevice(
                $this->licenseScope(),
                (string)($data['entitlementCode'] ?? ''),
                (array)($data['device'] ?? [])
            );
            return $this->bossOk($result, '设备点位已激活');
        } catch (LicenseFailure $e) {
            return $this->licenseFailureResponse($e);
        }
    }

    public function actionLicenseDeviceRelease()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = $this->licenseJsonBody();
        try {
            $this->licenseProvider()->releaseDevice(
                $this->licenseScope(),
                (int)($data['assignmentId'] ?? 0),
                (string)($data['operatorNo'] ?? '')
            );
            return $this->bossOk([], '设备点位已释放');
        } catch (LicenseFailure $e) {
            return $this->licenseFailureResponse($e);
        }
    }

    public function actionLicenseDeviceReplace()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = $this->licenseJsonBody();
        try {
            $provider = $this->licenseProvider();
            $scope = $this->licenseScope();
            $provider->releaseDevice($scope, (int)($data['assignmentId'] ?? 0), (string)($data['operatorNo'] ?? ''));
            $result = $provider->enrollDevice(
                $scope,
                (string)($data['entitlementCode'] ?? ''),
                (array)($data['device'] ?? [])
            );
            return $this->bossOk($result, '设备点位已转移');
        } catch (LicenseFailure $e) {
            return $this->licenseFailureResponse($e);
        }
    }

    public function actionLicenseTrialStart()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        return $this->bossFail('在线试用由厂商 License Service 签发，客户后端不能自行创建', 403, [
            'errorCode' => 'E_LICENSE_VENDOR_REQUIRED',
        ]);
    }

    public function actionLicenseRental()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $config = $this->licenseConfig();
        $serviceUrl = trim((string)($config['vendorLicenseServiceUrl'] ?? ''));
        if ($serviceUrl === '') {
            return $this->bossFail('厂商 License Service 尚未配置', 503, [
                'errorCode' => 'E_LICENSE_SERVICE_NOT_CONFIGURED',
            ]);
        }
        $body = $this->licenseJsonBody();
        $deviceId = trim((string)($body['deviceId'] ?? ''));
        if ($deviceId === '') {
            $deviceId = trim((string)($config['rentalDeviceId'] ?? ''));
        }
        if ($deviceId === '') {
            $deviceId = $this->machineCode();
        }
        try {
            $client = new CurlVendorLicenseClient(
                $serviceUrl,
                (string)($config['vendorLicenseServiceToken'] ?? ''),
                (string)($config['vendorLicenseServiceCaFile'] ?? ''),
                (string)($config['vendorLicenseServiceCertFile'] ?? ''),
                (string)($config['vendorLicenseServiceKeyFile'] ?? ''),
                max(1, (int)($config['vendorLicenseServiceTimeout'] ?? 10))
            );
            $result = $this->licenseRentalService($config)->renew(
                $client,
                $this->licenseScope(),
                $deviceId
            );
            $rental = $this->licenseRentalService($config)->current($this->licenseScope(), $deviceId);
            return $this->bossOk(['renewal' => $result, 'rental' => $rental], '在线授权租约已续约');
        } catch (LicenseFailure $e) {
            return $this->licenseFailureResponse($e);
        } catch (\Throwable $e) {
            return $this->bossFail('在线续约失败：' . $e->getMessage(), 502, [
                'errorCode' => 'E_LICENSE_RENTAL_FAILED',
            ]);
        }
    }

    private function licenseProvider(): DatabaseLicenseProvider
    {
        $config = $this->licenseConfig();
        $pdo = \Yii::$app->db->getMasterPdo();
        $audit = new LicenseAuditService($pdo);
        return new DatabaseLicenseProvider(
            $pdo,
            $this->licenseCatalog($config),
            new LicenseVerifier((array)$config['publicKeys']),
            new LicensePayloadValidator(),
            new DeviceSeatService($pdo, $audit),
            $this->licenseRentalService($config),
            new LicenseRevocationService(
                $pdo,
                new LicenseVerifier((array)$config['publicKeys']),
                $audit
            )
        );
    }

    private function licenseRentalService(array $config): LicenseRentalService
    {
        $pdo = \Yii::$app->db->getMasterPdo();
        return new LicenseRentalService(
            $pdo,
            new LicenseVerifier((array)$config['publicKeys']),
            new LicenseRentalValidator(),
            $this->licenseCatalog($config),
            new LicenseAuditService($pdo),
            (string)($config['rentalDeviceId'] ?? '')
        );
    }

    private function licenseCatalog(array $config): FeatureCatalog
    {
        return new FeatureCatalog((string)$config['featureCatalog']);
    }

    private function licenseScope(): LicenseScope
    {
        $config = $this->licenseConfig();
        return new LicenseScope(
            (string)$config['deploymentMode'],
            (string)$this->licenseRequestShopCode(),
            (string)$config['installationId']
        );
    }

    private function licenseConfig(): array
    {
        return require \Yii::getAlias('@app/config/license.php');
    }

    private function licenseJsonBody(): array
    {
        $data = json_decode((string)\Yii::$app->request->getRawBody(), true);
        return is_array($data) ? $data : [];
    }

    private function licenseFailureResponse(LicenseFailure $e)
    {
        return $this->bossFail($e->getMessage(), 400, [
            'errorCode' => $e->errorCode(),
            'params' => $e->params(),
        ]);
    }
}
