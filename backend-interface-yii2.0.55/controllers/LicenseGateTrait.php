<?php

declare(strict_types=1);

namespace app\controllers;

use app\services\license\DatabaseLicenseProvider;
use app\services\license\DeviceFingerprintVerifier;
use app\services\license\DeviceSeatService;
use app\services\license\FeatureCatalog;
use app\services\license\H5SessionService;
use app\services\license\LicenseAuditService;
use app\services\license\LicenseGate;
use app\services\license\LicensePayloadValidator;
use app\services\license\LicenseRoutePolicy;
use app\services\license\LicenseScope;
use app\services\license\LicenseVerifier;
use app\services\license\TableQrService;
use app\services\license\TokenCipher;

trait LicenseGateTrait
{
    protected function checkLicenseGate(string $actionId): bool
    {
        if (getenv('LICENSE_ENFORCEMENT') !== '1') {
            return true;
        }

        $config = require \Yii::getAlias('@app/config/license.php');
        $pdo = \Yii::$app->db->getMasterPdo();
        $catalog = new FeatureCatalog($config['featureCatalog']);
        $verifier = new LicenseVerifier((array)$config['publicKeys']);
        $validator = new LicensePayloadValidator();
        $audit = new LicenseAuditService($pdo);
        $seats = new DeviceSeatService($pdo, $audit);
        $provider = new DatabaseLicenseProvider($pdo, $catalog, $verifier, $validator, $seats);
        $policy = new LicenseRoutePolicy((string)$config['routeCatalog']);

        $channel = $this->licenseRequestChannel($actionId);
        $scope = new LicenseScope(
            (string)$config['deploymentMode'],
            (string)$this->currentShopCode(),
            (string)$config['installationId']
        );

        try {
            $h5 = null;
            $qrKeys = (array)$config['qrKeys'];
            if ($channel === 'h5' && $qrKeys !== [] && (string)$config['qrCurrentKeyVersion'] !== '') {
                $cipher = new TokenCipher($qrKeys, (string)$config['qrCurrentKeyVersion']);
                $h5 = new H5SessionService($pdo, new TableQrService($pdo, $cipher));
            }
            (new LicenseGate($policy, $provider, $h5))->authorize(
                $actionId,
                $channel,
                $scope,
                trim((string)\Yii::$app->request->headers->get('X-H5-Session', ''))
            );
            return true;
        } catch (\Throwable $e) {
            $code = $e instanceof \app\services\license\LicenseFailure
                ? $e->errorCode()
                : 'E_LICENSE_GATE_INTERNAL';
            \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
            \Yii::$app->response->data = [
                'success' => false,
                'code' => 403,
                'errorCode' => $code,
                'messageKey' => 'errors.license.denied',
                'message' => $e->getMessage(),
            ];
            return false;
        }
    }

    private function licenseRequestChannel(string $actionId): string
    {
        if (str_starts_with($actionId, 'h5-')) {
            return 'h5';
        }
        if ($this->hasValidKdsDevice() && (
            str_starts_with($actionId, 'kds-')
            || $actionId === 'printerslist'
            || str_starts_with($actionId, 'printer-')
            || str_starts_with($actionId, 'stall-')
        )) {
            return 'kds';
        }

        $deviceCode = trim((string)\Yii::$app->request->headers->get('X-Device-Code', ''));
        if ($deviceCode !== '' && $this->hasValidToken()) {
            $type = \Yii::$app->db->createCommand(
                "SELECT device_type FROM tbl_registered_devices
                  WHERE shop_code=:shop AND device_code=:code AND status='active'
                    AND device_type IN ('tablet','cashier') LIMIT 1",
                [':shop' => (string)$this->currentShopCode(), ':code' => $deviceCode]
            )->queryScalar();
            if ($type === 'tablet') {
                return 'tablet';
            }
        }
        return 'cashier';
    }
}
