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
        $sessionToken = trim((string)\Yii::$app->request->headers->get('X-H5-Session', ''));
        $h5 = null;
        $sessionShopCode = null;
        $qrKeys = (array)$config['qrKeys'];
        if ($channel === 'h5' && $qrKeys !== [] && (string)$config['qrCurrentKeyVersion'] !== '') {
            $cipher = new TokenCipher($qrKeys, (string)$config['qrCurrentKeyVersion']);
            $h5 = new H5SessionService($pdo, new TableQrService($pdo, $cipher));
            if ($sessionToken !== '') {
                try {
                    $sessionShopCode = (string)$h5->authenticate($sessionToken)['shop_code'];
                } catch (\Throwable $e) {
                    return $this->licenseGateFailure($e);
                }
            }
        }
        $scope = new LicenseScope(
            (string)$config['deploymentMode'],
            $sessionShopCode ?? (string)$this->currentShopCode(),
            (string)$config['installationId']
        );

        try {
            (new LicenseGate($policy, $provider, $h5))->authorize(
                $actionId,
                $channel,
                $scope,
                $sessionToken
            );
            return true;
        } catch (\Throwable $e) {
            return $this->licenseGateFailure($e);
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

        // Before the QR-session roll-out these endpoints were anonymous H5 APIs.
        // Once licensing is enforced they must not be misclassified as cashier
        // traffic merely because no device credential is present.
        $legacyH5Actions = [
            'table-list', 'table-open', 'table-order-submit', 'table-order-detail',
            'pos-order-pay', 'pos-order-pay-info', 'table-checkout',
        ];
        if (in_array($actionId, $legacyH5Actions, true)
            && !$this->hasBoundDevice()
            && !$this->hasValidToken()) {
            return 'h5';
        }
        return 'cashier';
    }

    private function licenseGateFailure(\Throwable $e): bool
    {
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
