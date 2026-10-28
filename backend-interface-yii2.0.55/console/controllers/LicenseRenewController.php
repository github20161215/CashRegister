<?php

declare(strict_types=1);

namespace app\console\controllers;

use app\services\license\CurlVendorLicenseClient;
use app\services\license\FeatureCatalog;
use app\services\license\LicenseAuditService;
use app\services\license\LicenseFailure;
use app\services\license\LicenseRentalService;
use app\services\license\LicenseRentalValidator;
use app\services\license\LicenseScope;
use app\services\license\LicenseVerifier;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Renew the signed online license rental.
 *
 * Schedule every six hours, for example:
 *   php yii license-renew/run --shop=SH-1027
 */
final class LicenseRenewController extends Controller
{
    public string $shop = '';
    public string $deviceId = '';

    public function options($actionID): array
    {
        return ['shop', 'deviceId'];
    }

    public function actionRun(): int
    {
        $config = require \Yii::getAlias('@app/config/license.php');
        $url = trim((string)($config['vendorLicenseServiceUrl'] ?? ''));
        if ($url === '') {
            $this->stderr("E_LICENSE_SERVICE_NOT_CONFIGURED\n");
            return ExitCode::CONFIG;
        }

        try {
            $scope = new LicenseScope(
                (string)$config['deploymentMode'],
                $this->shop,
                (string)$config['installationId']
            );
            $pdo = \Yii::$app->db->getMasterPdo();
            $verifier = new LicenseVerifier((array)$config['publicKeys']);
            $service = new LicenseRentalService(
                $pdo,
                $verifier,
                new LicenseRentalValidator(),
                new FeatureCatalog((string)$config['featureCatalog']),
                new LicenseAuditService($pdo),
                (string)($config['rentalDeviceId'] ?? '')
            );
            $client = new CurlVendorLicenseClient(
                $url,
                (string)($config['vendorLicenseServiceToken'] ?? ''),
                (string)($config['vendorLicenseServiceCaFile'] ?? ''),
                (string)($config['vendorLicenseServiceCertFile'] ?? ''),
                (string)($config['vendorLicenseServiceKeyFile'] ?? ''),
                max(1, (int)($config['vendorLicenseServiceTimeout'] ?? 10))
            );
            $deviceId = $this->deviceId !== ''
                ? $this->deviceId
                : (string)($config['rentalDeviceId'] ?? '');
            $renewal = $service->renew($client, $scope, $deviceId);
            $current = $service->current($scope, $deviceId);
            echo json_encode([
                'ok' => true,
                'scope' => $scope->key(),
                'renewal' => $renewal,
                'status' => $current['status'] ?? null,
                'expiresAt' => $current['expiresAt'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
            return ExitCode::OK;
        } catch (LicenseFailure $e) {
            $this->stderr(json_encode([
                'ok' => false,
                'errorCode' => $e->errorCode(),
                'message' => $e->getMessage(),
                'params' => $e->params(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        } catch (\Throwable $e) {
            $this->stderr(json_encode([
                'ok' => false,
                'errorCode' => 'E_LICENSE_RENEW_INTERNAL',
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }
}
