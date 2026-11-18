<?php

declare(strict_types=1);

namespace app\console\controllers;

use app\services\reservation\ReservationExpiryService;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * 预约自动过期（B5-07）。
 *
 *   php yii reservation-maintenance/expire
 *   php yii reservation-maintenance/expire --shop=SH-1027
 *   php yii reservation-maintenance/sync --shop=SH-1027
 *
 * 可重复调用：只有 status='待核销' 且 end_at < now 的预约会被处理，
 * 已核销 / 已取消 / 已过期的预约不会二次处理。
 */
final class ReservationMaintenanceController extends Controller
{
    public string $shop = '';
    public string $now = '';
    public int $limit = 500;

    public function options($actionID): array
    {
        return ['shop', 'now', 'limit'];
    }

    public function actionExpire(): int
    {
        try {
            $service = new ReservationExpiryService(\Yii::$app->db->getMasterPdo());
            $now = $this->now !== '' ? $this->now : ReservationExpiryService::nowShanghai();
            $result = $service->expireDue(
                $this->shop !== '' ? $this->shop : null,
                $now,
                max(1, $this->limit)
            );
            echo json_encode([
                'ok' => true,
                'action' => 'expire',
                'shop' => $this->shop,
                'now' => $now,
                'expired' => $result['expired'],
                'released' => $result['released'],
                'ids' => array_map(static fn($i) => (int)$i['id'], $result['items']),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
            return ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr(json_encode([
                'ok' => false,
                'action' => 'expire',
                'errorCode' => 'E_RESERVATION_EXPIRE_FAILED',
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    public function actionSync(): int
    {
        try {
            $service = new ReservationExpiryService(\Yii::$app->db->getMasterPdo());
            $now = $this->now !== '' ? $this->now : ReservationExpiryService::nowShanghai();
            $shops = [$this->shop];
            if ($this->shop === '') {
                $shops = \Yii::$app->db->createCommand(
                    'SELECT DISTINCT shop_code FROM tbl_tables ORDER BY shop_code ASC'
                )->queryColumn();
            }
            $out = [];
            foreach ($shops as $shop) {
                $shop = (string)$shop;
                if ($shop === '') continue;
                $r = $service->syncTableOccupancy($shop, $now);
                $out[] = [
                    'shop' => $shop,
                    'expired' => $r['expired'],
                    'reserved' => $r['reserved'],
                    'released' => $r['released'],
                ];
            }
            echo json_encode([
                'ok' => true,
                'action' => 'sync',
                'now' => $now,
                'shops' => $out,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
            return ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr(json_encode([
                'ok' => false,
                'action' => 'sync',
                'errorCode' => 'E_RESERVATION_SYNC_FAILED',
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }
}
