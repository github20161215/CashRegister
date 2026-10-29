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
use app\services\license\LicenseRentalService;
use app\services\license\LicenseRentalValidator;
use app\services\license\LicenseRevocationService;
use app\services\license\LicenseRoutePolicy;
use app\services\license\LicenseScope;
use app\services\license\LicenseVerifier;
use app\services\license\TableQrService;
use app\services\license\TokenCipher;

trait LicenseGateTrait
{
    protected function checkLicenseAdminGate(string $actionId): bool
    {
        $adminActions = [
            'license-import', 'license-request-code', 'license-rental', 'license-trial-start',
            'license-device-enable', 'license-device-release', 'license-device-replace',
        ];
        if (!in_array($actionId, $adminActions, true)) {
            return true;
        }
        try {
            $header = (string)\Yii::$app->request->headers->get('Authorization', '');
            $token = trim(preg_replace('/^Bearer\s+/i', '', $header));
            if ($token === '') {
                $body = json_decode((string)\Yii::$app->request->getRawBody(), true);
                $token = is_array($body) ? trim((string)($body['token'] ?? '')) : '';
            }
            if ($token === '') {
                throw new LicenseFailure('E_LICENSE_ADMIN_REQUIRED', 'License administration requires a manager token');
            }
            $row = \Yii::$app->db->createCommand(
                "SELECT role FROM tbl_cashiers
                  WHERE token=:token AND status='正常'
                    AND (token_expires_at IS NULL OR token_expires_at>=:now)
                  LIMIT 1",
                [':token' => $token, ':now' => date('Y-m-d H:i:s')]
            )->queryOne();
            $role = is_array($row) ? (string)($row['role'] ?? '') : '';
            if (!in_array($role, ['店长', '管理员', '老板', 'owner', 'manager', 'admin'], true)) {
                throw new LicenseFailure('E_LICENSE_ADMIN_REQUIRED', 'License administration requires a manager role');
            }
            return true;
        } catch (\Throwable $e) {
            return $this->licenseGateFailure($e);
        }
    }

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
        $rentals = new LicenseRentalService(
            $pdo,
            $verifier,
            new LicenseRentalValidator(),
            $catalog,
            $audit,
            (string)($config['rentalDeviceId'] ?? '')
        );
        $revocations = new LicenseRevocationService($pdo, $verifier, $audit);
        $provider = new DatabaseLicenseProvider(
            $pdo,
            $catalog,
            $verifier,
            $validator,
            $seats,
            $rentals,
            $revocations
        );
        try {
            $policy = new LicenseRoutePolicy((string)$config['routeCatalog']);
            $channel = $this->licenseRequestChannel($actionId);
            $route = $policy->classify($actionId, $channel);
        } catch (\Throwable $e) {
            return $this->licenseGateFailure($e);
        }
        $sessionToken = trim((string)\Yii::$app->request->headers->get('X-H5-Session', ''));
        $h5 = null;
        $sessionShopCode = null;
        $qrKeys = (array)$config['qrKeys'];
        if (($route['requiresSession'] ?? false) === true
            && $qrKeys !== []
            && (string)$config['qrCurrentKeyVersion'] !== '') {
            $cipher = new TokenCipher($qrKeys, (string)$config['qrCurrentKeyVersion']);
            $h5 = new H5SessionService($pdo, new TableQrService($pdo, $cipher));
            if ($sessionToken === '') {
                return $this->licenseGateFailure(
                    new LicenseFailure('E_H5_SESSION_REQUIRED', 'H5 session token is required')
                );
            }
            try {
                $sessionShopCode = (string)$h5->authenticate($sessionToken)['shop_code'];
            } catch (\Throwable $e) {
                return $this->licenseGateFailure($e);
            }
        }
        $scope = new LicenseScope(
            (string)$config['deploymentMode'],
            $sessionShopCode ?? (string)$this->licenseRequestShopCode(),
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
        if ($actionId === 'pos-promo-match'
            && trim((string)\Yii::$app->request->headers->get('X-H5-Session', '')) !== '') {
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

    /**
     * Resolve the tenant for license-only operations. A bound machine remains the
     * authority; browser/owner sessions fall back to the authenticated account's
     * shop rather than the legacy SH-1027 default.
     */
    protected function licenseRequestShopCode(): string
    {
        $kdsToken = trim((string)\Yii::$app->request->headers->get('X-Kds-Token', ''));
        $kdsCode = trim((string)\Yii::$app->request->headers->get('X-Machine-Code', ''));
        if ($kdsToken !== '' && $kdsCode !== '') {
            $kdsShop = \Yii::$app->db->createCommand(
                "SELECT shop_code FROM tbl_kds_devices
                  WHERE device_code=:device AND login_token=:token AND status=1
                  LIMIT 1",
                [':device' => $kdsCode, ':token' => $kdsToken]
            )->queryScalar();
            if (is_string($kdsShop) && $kdsShop !== '') {
                return $kdsShop;
            }
        }

        $machineCode = $this->machineCode();
        if ($machineCode !== '') {
            $boundShop = \Yii::$app->db->createCommand(
                "SELECT shop_code FROM tbl_device_binds
                  WHERE machine_code=:machine AND status='正常'
                  ORDER BY id DESC LIMIT 1",
                [':machine' => $machineCode]
            )->queryScalar();
            if (is_string($boundShop) && $boundShop !== '') {
                return $boundShop;
            }
        }

        $header = (string)\Yii::$app->request->headers->get('Authorization', '');
        $token = trim(preg_replace('/^Bearer\s+/i', '', $header));
        if ($token === '') {
            $body = json_decode((string)\Yii::$app->request->getRawBody(), true);
            $token = is_array($body) ? trim((string)($body['token'] ?? '')) : '';
        }
        if ($token !== '') {
            $tokenShop = \Yii::$app->db->createCommand(
                "SELECT shop_code FROM tbl_cashiers
                  WHERE token=:token AND status='正常'
                    AND (token_expires_at IS NULL OR token_expires_at>=:now)
                  LIMIT 1",
                [':token' => $token, ':now' => date('Y-m-d H:i:s')]
            )->queryScalar();
            if (is_string($tokenShop) && $tokenShop !== '') {
                return $tokenShop;
            }
        }
        if (method_exists($this, 'currentShopCode')) {
            return (string)$this->currentShopCode();
        }
        throw new LicenseFailure('E_LICENSE_SHOP_UNRESOLVED', 'Unable to resolve license shop');
    }
}
