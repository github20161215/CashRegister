<?php

declare(strict_types=1);

namespace app\controllers;

use app\services\license\DatabaseLicenseProvider;
use app\services\license\CurlVendorLicenseClient;
use app\services\license\DeviceFingerprintVerifier;
use app\services\license\DeviceSeatService;
use app\services\license\FeatureCatalog;
use app\services\license\LicenseAuditService;
use app\services\license\LicenseClock;
use app\services\license\LicenseClockSyncService;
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
            return $this->licenseImportFailure('许可证内容必须是 JSON 对象', [
                'errorCode' => 'E_LICENSE_PAYLOAD_INVALID',
            ]);
        }
        // Hardware fingerprint components are local installation facts. Never
        // accept them from the request body: an offline admin must not be able
        // to import a licence issued for different hardware.
        $config = $this->licenseConfig();
        $components = (array)($config['hardwareFingerprintComponents'] ?? []);

        try {
            $pdo = \Yii::$app->db->getMasterPdo();
            $audit = new LicenseAuditService($pdo);
            $verifier = new LicenseVerifier((array)$config['publicKeys']);
            $clock = $this->licenseClock($config, $pdo, $audit);
            if (($license['payload']['documentType'] ?? '') === 'revocation') {
                $result = (new LicenseRevocationService(
                    $pdo,
                    $verifier,
                    $audit,
                    $clock
                ))->import($license, $this->licenseScope());
                return $this->bossOk(
                    $result,
                    $result['idempotent'] ? '吊销清单已存在' : '吊销清单导入成功'
                );
            }
            if (($license['payload']['documentType'] ?? '') === 'clock-sync') {
                if ($clock === null) {
                    return $this->licenseImportFailure('授权时钟未初始化，无法导入 clock-sync', [
                        'errorCode' => 'E_LICENSE_CLOCK_UNAVAILABLE',
                    ]);
                }
                $result = (new LicenseClockSyncService($pdo, $verifier, $clock, $audit))
                    ->import($license, $this->licenseScope());
                return $this->bossOk(
                    $result,
                    $result['idempotent'] ? '时钟纠偏文件已存在' : '时钟纠偏文件导入成功'
                );
            }
            if ((string)$config['deploymentMode'] === 'offline' && $components === []) {
                return $this->licenseImportFailure('本机硬件指纹未初始化，无法导入离线许可证', [
                    'errorCode' => 'E_LICENSE_FINGERPRINT_INVALID',
                ]);
            }
            $catalog = $this->licenseCatalog($config);
            $imported = (new LicenseImporter(
                $pdo,
                $verifier,
                new LicensePayloadValidator(),
                $catalog,
                new DeviceFingerprintVerifier(),
                $clock
            ))->import($license, $this->licenseScope(), $components);
            return $this->bossOk($imported, $imported['idempotent'] ? '许可证已存在，无需重复导入' : '许可证导入成功');
        } catch (LicenseFailure $e) {
            return $this->licenseFailureResponse($e);
        } catch (\Throwable $e) {
            \Yii::$app->response->statusCode = 500;
            return $this->bossFail('许可证导入失败：' . $e->getMessage(), 500, ['success' => false]);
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
                'effectiveNow' => $snapshot['effectiveNow'] ?? null,
                'anomalyCount' => $snapshot['clock']['anomalyCount'] ?? 0,
                'clockSource' => $snapshot['clock']['source'] ?? null,
                'clockValid' => $snapshot['clock']['stateValid'] ?? null,
                'usedSeats' => $used,
                'devices' => $devices,
                'enforcementEnabled' => (bool)$config['enforcement'],
            ]);
        } catch (LicenseFailure $e) {
            return $this->licenseFailureResponse($e);
        }
    }

    /**
     * Manual "backup now" entry for the boss/license page.
     *
     * The request cannot choose a script or path: only the fixed offline
     * backup-now.ps1 under the install root is run. The action is in the
     * LicenseGate recovery group and still requires the normal manager token.
     */
    public function actionBackupNow()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $config = $this->licenseConfig();
            if ((string)($config['deploymentMode'] ?? '') !== 'offline') {
                \Yii::$app->response->statusCode = 403;
                return $this->bossFail('仅离线安装支持本机备份', 403, [
                    'success' => false,
                    'errorCode' => 'E_BACKUP_OFFLINE_ONLY',
                ]);
            }
            $body = $this->licenseJsonBody();
            if ($body !== []) {
                \Yii::$app->response->statusCode = 400;
                return $this->bossFail('备份接口不接受参数', 400, [
                    'success' => false,
                    'errorCode' => 'E_BACKUP_INVALID',
                ]);
            }
            $installRoot = rtrim((string)($config['installRoot'] ?? ''), "\/");
            $dataRoot = rtrim((string)($config['dataRoot'] ?? ''), "\/");
            if ($installRoot === '' || $dataRoot === '') {
                throw new \RuntimeException('offline install/data root is not configured');
            }
            if (is_file($dataRoot . '/backups/restore.journal.json')) {
                \Yii::$app->response->statusCode = 409;
                return $this->bossFail('存在未完成的恢复，不能备份', 409, [
                    'success' => false,
                    'errorCode' => 'E_BACKUP_RESTORE_PENDING',
                ]);
            }
            if (is_file($dataRoot . '/backups/maintenance.flag')) {
                \Yii::$app->response->statusCode = 409;
                return $this->bossFail('维护/恢复进行中，不能备份', 409, [
                    'success' => false,
                    'errorCode' => 'E_BACKUP_MAINTENANCE',
                ]);
            }
            $script = getenv('LSF_BACKUP_NOW_SCRIPT');
            if (!is_string($script) || $script === '') {
                $script = $installRoot . '/server/scripts/backup-now.ps1';
            }
            if (!is_file($script)) {
                \Yii::$app->response->statusCode = 500;
                return $this->bossFail('备份入口不可用', 500, [
                    'success' => false,
                    'errorCode' => 'E_BACKUP_UNAVAILABLE',
                ]);
            }
            $diagnosticsDir = $dataRoot . '/diagnostics';
            if (!is_dir($diagnosticsDir) && !@mkdir($diagnosticsDir, 0770, true) && !is_dir($diagnosticsDir)) {
                throw new \RuntimeException('cannot create diagnostics directory');
            }
            $logPath = $diagnosticsDir . '/backup-now-' . date('Ymd-His') . '.log';
            $command = 'cmd.exe /c start "" /B powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass'
                . ' -File ' . escapeshellarg($script)
                . ' -InstallRoot ' . escapeshellarg($installRoot)
                . ' -DataRoot ' . escapeshellarg($dataRoot)
                . ' -Json > ' . escapeshellarg($logPath) . ' 2>&1';
            $handle = @popen($command, 'r');
            if (!is_resource($handle)) {
                throw new \RuntimeException('cannot start backup process');
            }
            @pclose($handle);
            return $this->bossOk([
                'queued' => true,
                'requestedAt' => date('c'),
                'reportPath' => $diagnosticsDir . '/backup-report.json',
                'logPath' => $logPath,
            ], '备份已开始');
        } catch (\Throwable $e) {
            \Yii::$app->response->statusCode = 500;
            return $this->bossFail('备份启动失败: ' . $e->getMessage(), 500, [
                'success' => false,
                'errorCode' => 'E_BACKUP_FAILED',
            ]);
        }
    }

    /**
     * Latest manual/scheduled backup report. Read-only; the request cannot
     * choose a path.
     */
    public function actionBackupStatus()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $config = $this->licenseConfig();
            if ((string)($config['deploymentMode'] ?? '') !== 'offline') {
                \Yii::$app->response->statusCode = 403;
                return $this->bossFail('仅离线安装支持本机备份', 403, [
                    'success' => false,
                    'errorCode' => 'E_BACKUP_OFFLINE_ONLY',
                ]);
            }
            $dataRoot = rtrim((string)($config['dataRoot'] ?? ''), "\/");
            $reportPath = $dataRoot . '/diagnostics/backup-report.json';
            $report = is_file($reportPath)
                ? json_decode((string)@file_get_contents($reportPath), true)
                : null;
            return $this->bossOk([
                'available' => is_array($report),
                'report' => is_array($report) ? $report : null,
            ]);
        } catch (\Throwable $e) {
            \Yii::$app->response->statusCode = 500;
            return $this->bossFail('备份状态读取失败: ' . $e->getMessage(), 500, [
                'success' => false,
                'errorCode' => 'E_BACKUP_STATUS',
            ]);
        }
    }

    public function actionLicenseRequestCode()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $config = $this->licenseConfig();
        // Local installation fingerprint only; ignore any body-supplied values.

        $components = (array)($config['hardwareFingerprintComponents'] ?? []);
        if ($components === []) {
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
        $clock = $this->licenseClock($config, $pdo, $audit);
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
                $audit,
                $clock
            ),
            $clock,
            (array)($config['hardwareFingerprintComponents'] ?? []),
            new DeviceFingerprintVerifier()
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

    /**
     * Invalid licence envelopes/payloads are real HTTP 400s, not a 200
     * envelope carrying code=400.
     */
    private function licenseImportFailure(string $message, array $extra = [])
    {
        \Yii::$app->response->statusCode = 400;
        return $this->bossFail($message, 400, array_merge(['success' => false], $extra));
    }

    private function licenseFailureResponse(LicenseFailure $e)
    {
        \Yii::$app->response->statusCode = 400;
        return $this->bossFail($e->getMessage(), 400, [
            'success' => false,
            'errorCode' => $e->errorCode(),
            'params' => $e->params(),
        ]);
    }
}
