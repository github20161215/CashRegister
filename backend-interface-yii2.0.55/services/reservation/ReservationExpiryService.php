<?php

declare(strict_types=1);

namespace app\services\reservation;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * M2 预约自动过期与桌台占用同步。
 *
 * 时间口径：所有 start_at / end_at 均按 Asia/Shanghai 的本地时间字符串存储。
 * 并发策略：统一先锁 tbl_tables 行，再锁 tbl_reservations 行；与开台/取消的
 * 锁顺序一致，避免死锁。状态更新使用 status='待核销' 条件，重复执行不会重复释放。
 */
final class ReservationExpiryService
{
    public const TIMEZONE = 'Asia/Shanghai';
    public const STATUS_PENDING = '待核销';
    public const STATUS_VERIFIED = '已核销';
    public const STATUS_CANCELED = '已退';
    public const STATUS_EXPIRED = '已过期';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function nowShanghai(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE)))
            ->format('Y-m-d H:i:s');
    }

    /**
     * 过期所有已超过 end_at 的待核销预约，并仅在桌台仍由该预约占用时释放。
     *
     * @return array{expired:int,released:int,items:array<int,array<string,mixed>>}
     */
    public function expireDue(?string $shopCode = null, ?string $now = null, int $limit = 500): array
    {
        $now = $now !== null && $now !== '' ? $now : self::nowShanghai();
        $limit = max(1, min(2000, $limit));

        $where = "status = :pending AND end_at IS NOT NULL AND end_at < :now";
        $params = [':pending' => self::STATUS_PENDING, ':now' => $now];
        if ($shopCode !== null && $shopCode !== '') {
            $where .= ' AND shop_code = :shop';
            $params[':shop'] = $shopCode;
        }
        $st = $this->pdo->prepare(
            "SELECT id, shop_code, deposit_no, customer_name, table_id, table_no, area, end_at
               FROM tbl_reservations
              WHERE {$where}
              ORDER BY end_at ASC, id ASC
              LIMIT {$limit}"
        );
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $out = ['expired' => 0, 'released' => 0, 'items' => []];
        foreach ($rows as $candidate) {
            $this->pdo->beginTransaction();
            try {
                $table = null;
                $tableId = (int)$candidate['table_id'];
                if ($tableId > 0) {
                    // 与开台/取消保持同一锁顺序：先桌台，后预约。
                    $lock = $this->pdo->prepare(
                        'SELECT Id, Status, OrderId, ReservationId
                           FROM tbl_tables WHERE Id = :id AND shop_code = :shop FOR UPDATE'
                    );
                    $lock->execute([':id' => $tableId, ':shop' => (string)$candidate['shop_code']]);
                    $table = $lock->fetch(PDO::FETCH_ASSOC) ?: null;
                }

                $lock = $this->pdo->prepare(
                    'SELECT * FROM tbl_reservations WHERE id = :id AND shop_code = :shop FOR UPDATE'
                );
                $lock->execute([':id' => (int)$candidate['id'], ':shop' => (string)$candidate['shop_code']]);
                $resv = $lock->fetch(PDO::FETCH_ASSOC) ?: null;

                if (!$resv
                    || (string)$resv['status'] !== self::STATUS_PENDING
                    || $resv['end_at'] === null
                    || (string)$resv['end_at'] >= $now) {
                    $this->pdo->commit();
                    continue;
                }

                $upd = $this->pdo->prepare(
                    "UPDATE tbl_reservations
                        SET status = :expired, release_reason = :reason, released_at = :now
                      WHERE id = :id AND shop_code = :shop AND status = :pending"
                );
                $upd->execute([
                    ':expired' => self::STATUS_EXPIRED,
                    ':reason' => '预约结束未到店',
                    ':now' => $now,
                    ':id' => (int)$resv['id'],
                    ':shop' => (string)$resv['shop_code'],
                    ':pending' => self::STATUS_PENDING,
                ]);
                if ($upd->rowCount() !== 1) {
                    $this->pdo->commit();
                    continue;
                }

                $released = false;
                if ($table
                    && (int)$table['ReservationId'] === (int)$resv['id']
                    && (string)$table['Status'] === '已预订'
                    && (int)$table['OrderId'] === 0) {
                    $clear = $this->pdo->prepare(
                        "UPDATE tbl_tables
                            SET Status='空闲', ReservationId=0, CustomerName='', ReservedTime='',
                                RemainingTime='', Deposit=0
                          WHERE Id=:id AND shop_code=:shop AND ReservationId=:resv
                            AND Status='已预订' AND OrderId=0"
                    );
                    $clear->execute([
                        ':id' => (int)$table['Id'],
                        ':shop' => (string)$resv['shop_code'],
                        ':resv' => (int)$resv['id'],
                    ]);
                    $released = $clear->rowCount() === 1;
                }

                $this->pdo->commit();
                $out['expired']++;
                if ($released) {
                    $out['released']++;
                }
                $out['items'][] = [
                    'id' => (int)$resv['id'],
                    'shopCode' => (string)$resv['shop_code'],
                    'depositNo' => (string)$resv['deposit_no'],
                    'customerName' => (string)$resv['customer_name'],
                    'tableId' => (int)$resv['table_id'],
                    'tableNo' => (string)$resv['table_no'],
                    'area' => (string)$resv['area'],
                    'endAt' => (string)$resv['end_at'],
                    'released' => $released,
                ];
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }
        return $out;
    }

    /**
     * 查询兜底：先过期，再把今天进入预订窗口的待核销预约落到桌台。
     *
     * 只占用空闲且无订单的桌台；用餐中/待清台/已被其它预约占用时跳过，
     * 等桌台空闲后的下一次查询再占用。未来日期的预约不提前占桌。
     *
     * @return array{reserved:int,released:int,expired:int,items:array<int,array<string,mixed>>}
     */
    public function syncTableOccupancy(string $shopCode, ?string $now = null): array
    {
        $now = $now !== null && $now !== '' ? $now : self::nowShanghai();
        $expired = $this->expireDue($shopCode, $now);
        $out = [
            'reserved' => 0,
            'released' => 0,
            'expired' => $expired['expired'],
            'items' => [],
            'expiredItems' => $expired['items'],
        ];

        // 预约已取消/过期/核销，但桌台仍挂在该预约上 → 释放。
        $st = $this->pdo->prepare(
            "SELECT t.Id, t.ReservationId
               FROM tbl_tables t
               JOIN tbl_reservations r ON r.id = t.ReservationId AND r.shop_code = t.shop_code
              WHERE t.shop_code = :shop AND t.Status = '已预订' AND t.OrderId = 0
                AND t.ReservationId > 0 AND r.status <> :pending"
        );
        $st->execute([':shop' => $shopCode, ':pending' => self::STATUS_PENDING]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $this->pdo->beginTransaction();
            try {
                $lock = $this->pdo->prepare(
                    'SELECT Id, Status, OrderId, ReservationId FROM tbl_tables
                      WHERE Id = :id AND shop_code = :shop FOR UPDATE'
                );
                $lock->execute([':id' => (int)$row['Id'], ':shop' => $shopCode]);
                $table = $lock->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($table
                    && (string)$table['Status'] === '已预订'
                    && (int)$table['OrderId'] === 0
                    && (int)$table['ReservationId'] === (int)$row['ReservationId']) {
                    $upd = $this->pdo->prepare(
                        "UPDATE tbl_tables
                            SET Status='空闲', ReservationId=0, CustomerName='', ReservedTime='',
                                RemainingTime='', Deposit=0
                          WHERE Id=:id AND shop_code=:shop AND ReservationId=:resv"
                    );
                    $upd->execute([
                        ':id' => (int)$row['Id'],
                        ':shop' => $shopCode,
                        ':resv' => (int)$row['ReservationId'],
                    ]);
                    if ($upd->rowCount() === 1) {
                        $out['released']++;
                    }
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }

        // 今天 2 小时内开始、尚未结束的预约 → 占用空闲桌。
        $due = $this->pdo->prepare(
            "SELECT id, table_id, table_no, area, customer_name, start_at, end_at,
                    book_time, deposit_amount, guest_count
               FROM tbl_reservations
              WHERE shop_code = :shop AND status = :pending
                AND start_at IS NOT NULL AND end_at IS NOT NULL
                AND end_at > :now
                AND DATE(start_at) = DATE(:now2)
                AND start_at <= DATE_ADD(:now3, INTERVAL 2 HOUR)
              ORDER BY start_at ASC, id ASC"
        );
        $due->execute([
            ':shop' => $shopCode,
            ':pending' => self::STATUS_PENDING,
            ':now' => $now,
            ':now2' => $now,
            ':now3' => $now,
        ]);
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) ?: [] as $resv) {
            $tableId = (int)$resv['table_id'];
            if ($tableId <= 0) {
                continue;
            }
            $this->pdo->beginTransaction();
            try {
                $lock = $this->pdo->prepare(
                    'SELECT Id, Status, OrderId, ReservationId, People, Enabled FROM tbl_tables
                      WHERE Id = :id AND shop_code = :shop FOR UPDATE'
                );
                $lock->execute([':id' => $tableId, ':shop' => $shopCode]);
                $table = $lock->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$table || (int)($table['Enabled'] ?? 0) === 0) {
                    $this->pdo->commit();
                    continue;
                }
                $reservationId = (int)$resv['id'];
                $remaining = $this->remainingText((string)$resv['start_at'], $now);
                $deposit = round((float)$resv['deposit_amount'], 2);
                $bookTime = date('H:i', strtotime((string)$resv['start_at']));
                if ((string)$table['Status'] === '空闲' && (int)$table['OrderId'] === 0 && (int)$table['ReservationId'] === 0) {
                    $upd = $this->pdo->prepare(
                        "UPDATE tbl_tables
                            SET Status='已预订', ReservationId=:resv, CustomerName=:name,
                                ReservedTime=:time, RemainingTime=:remaining, Deposit=:deposit
                          WHERE Id=:id AND shop_code=:shop
                            AND Status='空闲' AND OrderId=0 AND ReservationId=0"
                    );
                    $upd->execute([
                        ':resv' => $reservationId,
                        ':name' => (string)$resv['customer_name'],
                        ':time' => $bookTime,
                        ':remaining' => $remaining,
                        ':deposit' => $deposit,
                        ':id' => $tableId,
                        ':shop' => $shopCode,
                    ]);
                    if ($upd->rowCount() === 1) {
                        $out['reserved']++;
                        $out['items'][] = ['id' => $reservationId, 'tableId' => $tableId, 'tableNo' => (string)$resv['table_no']];
                    }
                } elseif ((string)$table['Status'] === '已预订'
                    && (int)$table['ReservationId'] === $reservationId
                    && (int)$table['OrderId'] === 0) {
                    // 同一预约刷新倒计时/人数展示，不重复计数。
                    $upd = $this->pdo->prepare(
                        "UPDATE tbl_tables
                            SET CustomerName=:name, ReservedTime=:time, RemainingTime=:remaining, Deposit=:deposit
                          WHERE Id=:id AND shop_code=:shop AND ReservationId=:resv"
                    );
                    $upd->execute([
                        ':name' => (string)$resv['customer_name'],
                        ':time' => $bookTime,
                        ':remaining' => $remaining,
                        ':deposit' => $deposit,
                        ':id' => $tableId,
                        ':shop' => $shopCode,
                        ':resv' => $reservationId,
                    ]);
                }
                $this->pdo->commit();
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }

        return $out;
    }

    public function remainingText(string $startAt, string $now): string
    {
        $start = strtotime($startAt);
        $current = strtotime($now);
        if ($start === false || $current === false) {
            return '';
        }
        $diff = $start - $current;
        if ($diff <= 0) {
            return '已到预约时间';
        }
        $hours = (int)floor($diff / 3600);
        $minutes = (int)round(($diff % 3600) / 60);
        return $hours > 0 ? "{$hours}小时{$minutes}分" : "{$minutes}分钟";
    }
}
