<?php

declare(strict_types=1);

namespace app\console\controllers;

use app\services\license\H5SessionService;
use app\services\license\H5OpenRateLimiter;
use app\services\license\TableQrService;
use app\services\license\TokenCipher;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Daily retention maintenance:
 *   php yii license-maintenance/cleanup
 */
final class LicenseMaintenanceController extends Controller
{
    public int $days = 30;
    public int $batch = 1000;

    public function options($actionID): array
    {
        return ['days', 'batch'];
    }

    public function actionCleanup(): int
    {
        $config = require \Yii::getAlias('@app/config/license.php');
        $pdo = \Yii::$app->db->getMasterPdo();
        $keys = (array)$config['qrKeys'];
        $version = (string)$config['qrCurrentKeyVersion'];
        if ($keys === [] || $version === '') {
            $this->stderr("E_TOKEN_KEY_MISSING\n");
            return ExitCode::CONFIG;
        }
        try {
            $sessions = new H5SessionService(
                $pdo,
                new TableQrService($pdo, new TokenCipher($keys, $version))
            );
            $deletedSessions = $sessions->cleanup(max(0, $this->days), max(1, $this->batch));
            $attemptsDeleted = (new H5OpenRateLimiter($pdo))
                ->cleanup(7, max(1, $this->batch * 5));

            $cutoff = gmdate('Y-m-d H:i:s', time() - max(0, $this->days) * 86400);
            $st = $pdo->prepare(
                "DELETE FROM tbl_table_qr_tokens
                  WHERE status='revoked' AND rotated_at<:cutoff
                    AND NOT EXISTS (
                      SELECT 1 FROM tbl_h5_sessions s WHERE s.qr_token_id=tbl_table_qr_tokens.id
                    )
                  ORDER BY id ASC LIMIT :limit"
            );
            $st->bindValue(':cutoff', $cutoff);
            $st->bindValue(':limit', max(1, $this->batch), \PDO::PARAM_INT);
            $st->execute();
            $deletedQr = $st->rowCount();

            echo json_encode([
                'ok' => true,
                'sessionsDeleted' => $deletedSessions,
                'revokedQrDeleted' => $deletedQr,
                'openAttemptsDeleted' => $attemptsDeleted,
            ], JSON_UNESCAPED_SLASHES), "\n";
            return ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr(json_encode([
                'ok' => false,
                'errorCode' => 'E_LICENSE_CLEANUP_FAILED',
                'message' => $e->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }
    }
}
