<?php

declare(strict_types=1);

namespace app\controllers;

use app\services\license\H5SessionService;
use app\services\license\LicenseFailure;
use app\services\license\LicenseScope;
use app\services\license\TableQrService;
use app\services\license\TokenCipher;

trait TblgoodsH5SessionTrait
{
    public function actionH5SessionOpen()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $data = $this->h5JsonBody();
        $qrToken = trim((string)($data['qrToken'] ?? ''));
        if ($qrToken === '') {
            return $this->bossFail('缺少桌台二维码凭据', 400, ['errorCode' => 'E_TABLE_QR_REQUIRED']);
        }
        try {
            $service = $this->h5SessionService();
            $scope = $this->h5LicenseScope();
            $allowed = true;
            if ((bool)$this->h5LicenseConfig()['enforcement']) {
                try {
                    $this->licenseProvider()->checkFeature($scope, 'scan_order.shop');
                } catch (LicenseFailure $e) {
                    $allowed = false;
                }
            }
            return $this->bossOk($service->open($qrToken, $allowed));
        } catch (LicenseFailure $e) {
            return $this->bossFail($e->getMessage(), 400, ['errorCode' => $e->errorCode()]);
        }
    }

    public function actionH5OrderRecover()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $session = $this->h5SessionService()->bindCurrentOrder($this->h5Token());
            return $this->bossOk([
                'orderId' => (int)$session['order_id'],
                'orderKey' => (string)$session['order_key'],
                'tableId' => (int)$session['table_id'],
                'shopCode' => (string)$session['shop_code'],
            ], '已恢复当前桌订单');
        } catch (LicenseFailure $e) {
            return $this->bossFail($e->getMessage(), 400, ['errorCode' => $e->errorCode()]);
        }
    }

    public function actionH5TableDetail()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $session = $this->h5SessionService()->authenticate($this->h5Token());
            $orderId = (int)($this->h5JsonBody()['orderId'] ?? 0);
            if ($orderId <= 0 || $orderId !== (int)$session['order_id']) {
                throw new LicenseFailure('E_H5_ORDER_SCOPE', 'Order does not belong to this table session');
            }
            $ctx = [
                'shopCode' => (string)$session['shop_code'],
                'opNo' => '',
                'opName' => '顾客扫码点餐',
                'source' => 'H5',
                'device' => 'H5扫码点餐',
            ];
            $r = $this->tableOrderDetailCore($ctx, ['orderId' => $orderId]);
            return ['success' => $r['ok'], 'message' => $r['message'] ?? '', 'data' => $r['data'] ?? []];
        } catch (LicenseFailure $e) {
            return $this->bossFail($e->getMessage(), 400, ['errorCode' => $e->errorCode()]);
        }
    }

    public function actionH5OrderSubmit()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $session = $this->h5SessionService()->authenticate($this->h5Token());
            $rawBody = (string)\Yii::$app->request->getRawBody();
            $body = json_decode($rawBody, true);
            if (!is_array($body)) {
                throw new LicenseFailure('E_PARAM_INVALID', 'Request body must be a JSON object');
            }
            $orderId = (int)($body['orderId'] ?? 0);
            if ($orderId <= 0 || $orderId !== (int)$session['order_id']) {
                throw new LicenseFailure('E_H5_ORDER_SCOPE', 'Order does not belong to this table session');
            }
            $clientActionId = trim((string)($body['clientActionId'] ?? ''));
            if ($clientActionId !== '') {
                $guard = $this->clientActionGuard(
                    (string)$session['shop_code'],
                    $clientActionId,
                    'table-order-submit',
                    $rawBody
                );
                if ($guard !== null) {
                    return $guard;
                }
            }
            $ctx = [
                'shopCode' => (string)$session['shop_code'],
                'opNo' => '',
                'opName' => '顾客扫码点餐',
                'source' => 'H5',
                'device' => 'H5扫码点餐',
            ];
            $body['orderId'] = $orderId;
            $r = $this->tableOrderSubmitCore($ctx, $body, $clientActionId, hash('sha256', $rawBody));
            if (!empty($r['inFlight'])) {
                return $this->clientActionError(409, 'E_ACTION_IN_FLIGHT', (string)($r['message'] ?? '请求处理中'));
            }
            return ['success' => $r['ok'], 'message' => $r['message'] ?? '', 'data' => $r['data'] ?? []];
        } catch (LicenseFailure $e) {
            return $this->bossFail($e->getMessage(), 400, ['errorCode' => $e->errorCode()]);
        }
    }

    private function h5Token(): string
    {
        $token = trim((string)\Yii::$app->request->headers->get('X-H5-Session', ''));
        if ($token === '') {
            throw new LicenseFailure('E_H5_SESSION_REQUIRED', 'H5 session token is required');
        }
        return $token;
    }

    private function h5JsonBody(): array
    {
        $data = json_decode((string)\Yii::$app->request->getRawBody(), true);
        return is_array($data) ? $data : [];
    }

    private function h5LicenseConfig(): array
    {
        return require \Yii::getAlias('@app/config/license.php');
    }

    private function h5LicenseScope(): LicenseScope
    {
        $config = $this->h5LicenseConfig();
        return new LicenseScope(
            (string)$config['deploymentMode'],
            (string)$this->currentShopCode(),
            (string)$config['installationId']
        );
    }

    private function h5SessionService(): H5SessionService
    {
        $config = $this->h5LicenseConfig();
        $keys = (array)$config['qrKeys'];
        $version = (string)$config['qrCurrentKeyVersion'];
        if ($keys === [] || $version === '') {
            throw new LicenseFailure('E_TOKEN_KEY_MISSING', 'H5 QR encryption keys are not configured');
        }
        return new H5SessionService(
            \Yii::$app->db->getMasterPdo(),
            new TableQrService(
                \Yii::$app->db->getMasterPdo(),
                new TokenCipher($keys, $version)
            )
        );
    }
}
