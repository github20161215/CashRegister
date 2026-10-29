<?php

declare(strict_types=1);

namespace app\controllers;

use app\services\license\H5SessionService;
use app\services\license\H5OpenRateLimiter;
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
            return $this->h5Fail('缺少桌台二维码凭据', 400, 'E_TABLE_QR_REQUIRED');
        }
        $ip = (string)\Yii::$app->request->userIP;
        $limiter = new H5OpenRateLimiter(\Yii::$app->db->getMasterPdo());
        try {
            $limiter->assertAllowed($ip, $qrToken);
            $service = $this->h5SessionService();
            $resolved = $service->preview($qrToken);
            $shopCode = (string)$resolved['qr']['shop_code'];
            $allowed = true;
            if ((bool)$this->h5LicenseConfig()['enforcement']) {
                try {
                    $this->licenseProvider()->checkFeature($this->h5LicenseScope($shopCode), 'scan_order.shop');
                } catch (LicenseFailure $e) {
                    $allowed = false;
                }
            }
            $session = $service->openResolved($resolved, $allowed);
            $limiter->record($ip, $qrToken, true);
            return $this->h5Ok($session);
        } catch (LicenseFailure $e) {
            if ($e->errorCode() !== 'E_H5_RATE_LIMITED') {
                try {
                    $limiter->record($ip, $qrToken, false, $e->errorCode());
                } catch (\Throwable $ignored) {
                }
            }
            return $this->h5Failure($e);
        }
    }

    /**
     * Create the table's first order. The client cannot choose a table: shop and
     * table are read from the QR-bound session. The row lock closes the race where
     * two guests scan the same idle table at the same time.
     */
    public function actionH5TableOpen()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $db = \Yii::$app->db;
        $token = $this->h5Token();
        $tx = $db->beginTransaction();
        try {
            $service = $this->h5SessionService();
            $session = $service->authenticate($token);
            if ((int)$session['order_id'] > 0) {
                throw new LicenseFailure('E_H5_ORDER_EXISTS', 'This H5 session already has an order');
            }

            $row = $db->createCommand(
                'SELECT Id, TableNo, Area, People, Status, Enabled, OrderId
                   FROM tbl_tables WHERE Id=:table AND shop_code=:shop FOR UPDATE',
                [':table' => (int)$session['table_id'], ':shop' => (string)$session['shop_code']]
            )->queryOne();
            if (!$row) {
                throw new LicenseFailure('E_H5_TABLE_NOT_FOUND', 'Table does not exist');
            }
            if ((int)$row['Enabled'] === 0 || trim((string)$row['Status']) !== '空闲' || (int)$row['OrderId'] > 0) {
                throw new LicenseFailure('E_H5_TABLE_BUSY', 'Table is not idle');
            }

            $body = $this->h5JsonBody();
            $people = max(1, min(99, (int)($body['people'] ?? $row['People'])));
            $ctx = $this->h5BusinessContext($session);
            $r = $this->tableOpenCore($ctx, [
                'tableId' => (int)$session['table_id'],
                'people' => $people,
                'operatorNo' => '',
                'device' => 'H5扫码点餐',
            ]);
            if (empty($r['ok'])) {
                throw new LicenseFailure(
                    'E_H5_TABLE_OPEN_FAILED',
                    (string)($r['message'] ?? 'Unable to open the table')
                );
            }

            $bound = $service->bindCurrentOrder($token);
            $tx->commit();
            return $this->h5Ok([
                'orderId' => (int)$bound['order_id'],
                'orderKey' => (string)$bound['order_key'],
                'shopCode' => (string)$bound['shop_code'],
                'tableId' => (int)$bound['table_id'],
                'table' => $this->h5TablePayload($row, (int)$bound['order_id']),
            ], '已开台');
        } catch (LicenseFailure $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            return $this->h5Failure($e);
        } catch (\Throwable $e) {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            return $this->h5Fail('开台失败', 500, 'E_H5_TABLE_OPEN_INTERNAL');
        }
    }

    public function actionH5OrderRecover()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $service = $this->h5SessionService();
            $session = $service->bindCurrentOrder($this->h5Token());
            return $this->h5Ok([
                'orderId' => (int)$session['order_id'],
                'orderKey' => (string)$session['order_key'],
                'tableId' => (int)$session['table_id'],
                'shopCode' => (string)$session['shop_code'],
            ], '已恢复当前桌订单');
        } catch (LicenseFailure $e) {
            return $this->h5Failure($e);
        }
    }

    public function actionH5TableDetail()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $token = $this->h5Token();
            $session = $this->h5SessionService()->bindCurrentOrder($token);
            $orderId = (int)($this->h5JsonBody()['orderId'] ?? 0);
            if ($orderId <= 0 || $orderId !== (int)$session['order_id']) {
                throw new LicenseFailure('E_H5_ORDER_SCOPE', 'Order does not belong to this table session');
            }
            $r = $this->tableOrderDetailCore($this->h5BusinessContext($session), ['orderId' => $orderId]);
            if (!empty($r['ok'])) {
                $r['data'] = is_array($r['data'] ?? null) ? $r['data'] : [];
                $r['data']['orderKey'] = (string)$session['order_key'];
            }
            return [
                'success' => !empty($r['ok']),
                'message' => (string)($r['message'] ?? ''),
                'data' => (array)($r['data'] ?? []),
            ];
        } catch (LicenseFailure $e) {
            return $this->h5Failure($e);
        }
    }

    public function actionH5OrderSubmit()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $token = $this->h5Token();
            $session = $this->h5SessionService()->authenticate($token);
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
            $body['orderId'] = $orderId;
            $r = $this->tableOrderSubmitCore(
                $this->h5BusinessContext($session),
                $body,
                $clientActionId,
                hash('sha256', $rawBody)
            );
            if (!empty($r['inFlight'])) {
                return $this->clientActionError(409, 'E_ACTION_IN_FLIGHT', (string)($r['message'] ?? '请求处理中'));
            }
            if (!empty($r['ok'])) {
                $session = $this->h5SessionService()->bindCurrentOrder($token);
                $r['data'] = is_array($r['data'] ?? null) ? $r['data'] : [];
                $r['data']['orderKey'] = (string)$session['order_key'];
            }
            return [
                'success' => !empty($r['ok']),
                'message' => (string)($r['message'] ?? ''),
                'data' => (array)($r['data'] ?? []),
            ];
        } catch (LicenseFailure $e) {
            return $this->h5Failure($e);
        }
    }

    /**
     * H5 payment wrapper. Order ownership is proved by the session hash plus the
     * orderKey digest before the shared cashier payment core is invoked.
     */
    public function actionH5OrderPay()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        try {
            $token = $this->h5Token();
            $body = $this->h5JsonBody();
            $orderId = (int)($body['orderId'] ?? 0);
            $orderKey = trim((string)($body['orderKey'] ?? ''));
            $session = $this->h5SessionService()->authorizePayment($token, $orderId, $orderKey);
            $r = $this->recordPaymentCore($this->h5BusinessContext($session), $body);
            return [
                'success' => !empty($r['ok']),
                'message' => (string)($r['message'] ?? ''),
                'data' => (array)($r['data'] ?? []),
            ];
        } catch (LicenseFailure $e) {
            return $this->h5Failure($e);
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

    private function h5LicenseScope(?string $shopCode = null): LicenseScope
    {
        $config = $this->h5LicenseConfig();
        return new LicenseScope(
            (string)$config['deploymentMode'],
            $shopCode ?? (string)$this->currentShopCode(),
            (string)$config['installationId']
        );
    }

    private function h5SessionService(): H5SessionService
    {
        return new H5SessionService(
            \Yii::$app->db->getMasterPdo(),
            $this->tableQrService()
        );
    }

    private function tableQrService(): TableQrService
    {
        $config = $this->h5LicenseConfig();
        $keys = (array)$config['qrKeys'];
        $version = (string)$config['qrCurrentKeyVersion'];
        if ($keys === [] || $version === '') {
            throw new LicenseFailure('E_TOKEN_KEY_MISSING', 'H5 QR encryption keys are not configured');
        }
        return new TableQrService(
            \Yii::$app->db->getMasterPdo(),
            new TokenCipher($keys, $version)
        );
    }

    /** Stable server-side context used by table/order/payment cores. */
    private function h5BusinessContext(array $session): array
    {
        return [
            'shopCode' => (string)$session['shop_code'],
            'opNo' => '',
            'opName' => '顾客扫码点餐',
            'source' => 'H5',
            'device' => 'H5扫码点餐',
        ];
    }

    /**
     * Resolve an optional H5 session to its shop. Used by shared read endpoints
     * such as pos-menu and promo matching so they cannot fall back to SH-1027.
     */
    protected function h5OptionalShopCode(): ?string
    {
        $token = trim((string)\Yii::$app->request->headers->get('X-H5-Session', ''));
        if ($token === '') {
            return null;
        }
        try {
            return (string)$this->h5SessionService()->authenticate($token)['shop_code'];
        } catch (\Throwable $e) {
            if (getenv('LICENSE_ENFORCEMENT') !== '1') {
                return null;
            }
            throw $e;
        }
    }

    protected function h5RequiredShopCode(): string
    {
        $shopCode = $this->h5OptionalShopCode();
        if ($shopCode !== null) {
            return $shopCode;
        }
        if (getenv('LICENSE_ENFORCEMENT') !== '1') {
            return (string)$this->currentShopCode();
        }
        throw new LicenseFailure('E_H5_SESSION_REQUIRED', 'H5 session token is required');
    }

    private function h5TablePayload(array $table, int $orderId = 0): array
    {
        return [
            'id' => (int)$table['Id'],
            'tableNo' => (string)$table['TableNo'],
            'area' => (string)$table['Area'],
            'people' => (int)$table['People'],
            'status' => (string)$table['Status'],
            'orderId' => $orderId,
        ];
    }

    private function h5Ok(array $data = [], string $message = ''): array
    {
        return ['success' => true, 'code' => 200, 'message' => $message, 'data' => $data];
    }

    private function h5Fail(string $message, int $code = 400, string $errorCode = 'E_H5_REQUEST'): array
    {
        return ['success' => false, 'code' => $code, 'errorCode' => $errorCode, 'message' => $message, 'data' => null];
    }

    private function h5Failure(LicenseFailure $e): array
    {
        return $this->h5Fail($e->getMessage(), 400, $e->errorCode());
    }
}
