<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;

final class H5SessionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TableQrService $tableQr,
        private readonly int $ttlSeconds = 7200
    ) {
    }

    public function open(string $qrToken, bool $scanOrderAllowed): array
    {
        return $this->openResolved($this->preview($qrToken), $scanOrderAllowed);
    }

    /**
     * Resolve the QR token without creating a session.
     *
     * This lets the caller evaluate the shop-scoped scan-order entitlement before
     * issuing a session, and gives the landing page the table data it needs
     * without exposing an enumerable table-list endpoint.
     */
    public function preview(string $qrToken): array
    {
        $qr = $this->tableQr->resolve($qrToken);
        $st = $this->pdo->prepare(
            'SELECT Id, TableNo, Area, People, Status, OrderId, Enabled
               FROM tbl_tables WHERE Id=:table AND shop_code=:shop LIMIT 1'
        );
        $st->execute([
            ':table' => (int)$qr['table_id'],
            ':shop' => (string)$qr['shop_code'],
        ]);
        $table = $st->fetch(PDO::FETCH_ASSOC);
        if (!$table) {
            throw new LicenseFailure('E_TABLE_QR_STALE', 'Table QR points to a missing table');
        }
        if ((int)($table['Enabled'] ?? 0) !== 1) {
            throw new LicenseFailure('E_TABLE_DISABLED', 'Table is disabled');
        }
        return ['qr' => $qr, 'table' => $table];
    }

    public function openResolved(array $resolved, bool $scanOrderAllowed): array
    {
        $qr = (array)$resolved['qr'];
        $table = (array)$resolved['table'];
        $sessionToken = bin2hex(random_bytes(32));
        $now = date('Y-m-d H:i:s');
        $expires = date('Y-m-d H:i:s', time() + $this->ttlSeconds);
        $this->pdo->prepare(
            "INSERT INTO tbl_h5_sessions
             (session_hash,qr_token_id,shop_code,table_id,order_id,order_key_hash,nonce,
              status,issued_at,expires_at,last_seen_at)
             VALUES (:session_hash,:qr_id,:shop,:table,0,'',:nonce,'active',:issued,:expires,:seen)"
        )->execute([
            ':session_hash' => hash('sha256', $sessionToken),
            ':qr_id' => (int)$qr['id'],
            ':shop' => (string)$qr['shop_code'],
            ':table' => (int)$qr['table_id'],
            ':nonce' => bin2hex(random_bytes(16)),
            ':issued' => $now,
            ':expires' => $expires,
            ':seen' => $now,
        ]);

        return [
            'sessionToken' => $sessionToken,
            'expiresAt' => $expires,
            'scanOrderAllowed' => $scanOrderAllowed,
            'shopCode' => (string)$qr['shop_code'],
            'tableId' => (int)$qr['table_id'],
            'table' => [
                'id' => (int)$table['Id'],
                'tableNo' => (string)$table['TableNo'],
                'area' => (string)$table['Area'],
                'people' => (int)$table['People'],
                'status' => (string)$table['Status'],
                'orderId' => (int)$table['OrderId'],
            ],
        ];
    }

    public function authenticate(string $sessionToken): array
    {
        $st = $this->pdo->prepare(
            "SELECT * FROM tbl_h5_sessions
              WHERE session_hash=:hash AND status='active' LIMIT 1"
        );
        $st->execute([':hash' => hash('sha256', $sessionToken)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new LicenseFailure('E_H5_SESSION_INVALID', 'H5 session is invalid');
        }
        if (strtotime((string)$row['expires_at']) <= time()) {
            $this->pdo->prepare("UPDATE tbl_h5_sessions SET status='expired' WHERE id=:id")
                ->execute([':id' => (int)$row['id']]);
            throw new LicenseFailure('E_H5_SESSION_EXPIRED', 'H5 session has expired');
        }
        $this->pdo->prepare('UPDATE tbl_h5_sessions SET last_seen_at=:now WHERE id=:id')
            ->execute([':now' => date('Y-m-d H:i:s'), ':id' => (int)$row['id']]);
        return $row;
    }

    public function bindCurrentOrder(string $sessionToken): array
    {
        $session = $this->authenticate($sessionToken);
        $st = $this->pdo->prepare(
            "SELECT t.OrderId
               FROM tbl_tables t
               JOIN tbl_orders o ON o.Id=t.OrderId AND o.shop_code=t.shop_code
              WHERE t.Id=:table AND t.shop_code=:shop
                AND t.OrderId>0 AND o.Status='进行中'
              LIMIT 1"
        );
        $st->execute([':table' => (int)$session['table_id'], ':shop' => (string)$session['shop_code']]);
        $orderId = (int)($st->fetchColumn() ?: 0);
        if ($orderId <= 0) {
            throw new LicenseFailure('E_H5_ORDER_NOT_FOUND', 'No active order for this table');
        }
        $key = $this->ensureOrderKey($orderId);
        $this->pdo->prepare(
            'UPDATE tbl_h5_sessions SET order_id=:order_id,order_key_hash=:key_hash WHERE id=:id'
        )->execute([
            ':order_id' => $orderId,
            ':key_hash' => hash('sha256', $key),
            ':id' => (int)$session['id'],
        ]);
        $session['order_id'] = $orderId;
        $session['order_key'] = $key;
        return $session;
    }

    public function authorizePayment(string $sessionToken, int $orderId, string $orderKey): array
    {
        $session = $this->authenticate($sessionToken);
        if ((int)$session['order_id'] <= 0 || (int)$session['order_id'] !== $orderId
            || !hash_equals((string)$session['order_key_hash'], hash('sha256', $orderKey))) {
            throw new LicenseFailure('E_H5_PAYMENT_FORBIDDEN', 'Payment does not belong to this session');
        }
        return $session;
    }

    public function cleanup(int $olderThanDays = 30, int $batchSize = 1000): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(0, $olderThanDays) * 86400);
        $st = $this->pdo->prepare(
            "DELETE FROM tbl_h5_sessions
              WHERE status IN ('expired','revoked') AND expires_at<:cutoff
              ORDER BY id ASC LIMIT :limit"
        );
        $st->bindValue(':cutoff', $cutoff);
        $st->bindValue(':limit', max(1, $batchSize), PDO::PARAM_INT);
        $st->execute();
        return $st->rowCount();
    }

    private function ensureOrderKey(int $orderId): string
    {
        $st = $this->pdo->prepare('SELECT order_key FROM tbl_order_keys WHERE order_id=:id LIMIT 1');
        $st->execute([':id' => $orderId]);
        $key = $st->fetchColumn();
        if (is_string($key) && $key !== '') {
            return $key;
        }
        $key = bin2hex(random_bytes(16));
        $this->pdo->prepare(
            'INSERT INTO tbl_order_keys (order_id,order_key,created_at) VALUES (:id,:key,:created)'
        )->execute([':id' => $orderId, ':key' => $key, ':created' => date('Y-m-d H:i:s')]);
        return $key;
    }
}
