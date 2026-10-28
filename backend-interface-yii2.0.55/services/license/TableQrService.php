<?php

declare(strict_types=1);

namespace app\services\license;

use PDO;

final class TableQrService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly TokenCipher $cipher
    ) {
    }

    public function createOrRotate(string $shopCode, int $tableId): string
    {
        if ($shopCode === '' || $tableId <= 0) {
            throw new LicenseFailure('E_TABLE_QR_PARAMS', 'shopCode and tableId are required');
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $ciphertext = json_encode($this->cipher->encrypt($token), JSON_UNESCAPED_UNICODE);
        $now = date('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                "UPDATE tbl_table_qr_tokens SET status='revoked',rotated_at=:now
                  WHERE shop_code=:shop AND table_id=:table AND status='active'"
            )->execute([':now' => $now, ':shop' => $shopCode, ':table' => $tableId]);
            $this->pdo->prepare(
                "INSERT INTO tbl_table_qr_tokens
                 (shop_code,table_id,status,token_hash,token_ciphertext,created_at)
                 VALUES (:shop,:table,'active',:hash,:cipher,:created)"
            )->execute([
                ':shop' => $shopCode,
                ':table' => $tableId,
                ':hash' => $hash,
                ':cipher' => $ciphertext,
                ':created' => $now,
            ]);
            $this->pdo->commit();
            return $token;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e instanceof LicenseFailure
                ? $e
                : new LicenseFailure('E_TABLE_QR_CREATE', $e->getMessage());
        }
    }

    /**
     * Return the current printable token, creating it only when the table has no
     * active token. Reading/downloading QR pages must not rotate a valid poster.
     */
    public function ensureActive(string $shopCode, int $tableId): string
    {
        if ($shopCode === '' || $tableId <= 0) {
            throw new LicenseFailure('E_TABLE_QR_PARAMS', 'shopCode and tableId are required');
        }
        $st = $this->pdo->prepare(
            "SELECT id FROM tbl_table_qr_tokens
              WHERE shop_code=:shop AND table_id=:table AND status='active'
              ORDER BY id DESC LIMIT 1"
        );
        $st->execute([':shop' => $shopCode, ':table' => $tableId]);
        $id = (int)($st->fetchColumn() ?: 0);
        if ($id > 0) {
            return $this->plaintext($id);
        }
        try {
            return $this->createOrRotate($shopCode, $tableId);
        } catch (\Throwable $e) {
            // Concurrent creation: another request won the active-token unique key.
            $st->execute([':shop' => $shopCode, ':table' => $tableId]);
            $id = (int)($st->fetchColumn() ?: 0);
            if ($id > 0) {
                return $this->plaintext($id);
            }
            throw $e instanceof LicenseFailure
                ? $e
                : new LicenseFailure('E_TABLE_QR_CREATE', $e->getMessage());
        }
    }

    public function resolve(string $token): array
    {
        $st = $this->pdo->prepare(
            "SELECT * FROM tbl_table_qr_tokens WHERE token_hash=:hash AND status='active' LIMIT 1"
        );
        $st->execute([':hash' => hash('sha256', $token)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new LicenseFailure('E_TABLE_QR_INVALID', 'Table QR token is invalid or revoked');
        }
        return $row;
    }

    public function plaintext(int $tokenId): string
    {
        $st = $this->pdo->prepare('SELECT token_ciphertext FROM tbl_table_qr_tokens WHERE id=:id');
        $st->execute([':id' => $tokenId]);
        $raw = $st->fetchColumn();
        if (!is_string($raw)) {
            throw new LicenseFailure('E_TABLE_QR_NOT_FOUND', 'Table QR token not found');
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            throw new LicenseFailure('E_TOKEN_CIPHERTEXT_INVALID', 'Invalid encrypted token payload');
        }
        return $this->cipher->decrypt($payload);
    }
}
