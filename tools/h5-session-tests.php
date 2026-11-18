<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$service = $root . '/backend-interface-yii2.0.55/services/license';
require $service . '/LicenseFailure.php';
require $root . '/backend-interface-yii2.0.55/services/crypto/Aes256Gcm.php';
require $service . '/TokenCipher.php';
require $service . '/TableQrService.php';
require $service . '/H5SessionService.php';
require $service . '/H5OpenRateLimiter.php';

use app\services\license\H5SessionService;
use app\services\license\H5OpenRateLimiter;
use app\services\license\LicenseFailure;
use app\services\license\TableQrService;
use app\services\license\TokenCipher;

$dsn = getenv('LICENSE_TEST_DSN') ?: '';
$user = getenv('LICENSE_TEST_USER') ?: '';
$pass = getenv('LICENSE_TEST_PASS') ?: '';
if ($dsn === '') {
    fwrite(STDERR, "LICENSE_TEST_DSN is required\n");
    exit(2);
}
$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('DELETE FROM tbl_h5_sessions');
$pdo->exec('DELETE FROM tbl_table_qr_tokens');
$pdo->exec('DELETE FROM tbl_order_keys');
$pdo->exec('DELETE FROM tbl_h5_open_attempts');
$pdo->exec('DELETE FROM tbl_tables');
$pdo->exec('DELETE FROM tbl_orders WHERE Id IN (101,102,103)');
$pdo->exec(
    "INSERT INTO tbl_orders (Id,shop_code,OrderNo,TableNo,People,Status,Time)
     VALUES (101,'S-H5','O101','A01',2,'进行中','2026-10-28 12:00:00'),
            (102,'S-H5','O102','A02',4,'进行中','2026-10-28 12:01:00'),
            (103,'S-H5','O103','A03',2,'已结账','2026-10-28 11:00:00')"
);
$pdo->exec(
    "INSERT INTO tbl_tables (Id,shop_code,TableNo,Area,People,Status,OrderId)
     VALUES (1,'S-H5','A01','大厅',2,'用餐中',101),
            (2,'S-H5','A02','大厅',4,'用餐中',102),
            (3,'S-H5','A03','大厅',2,'待清台',103)"
);

$passCount = 0;
$failCount = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passCount, $failCount;
    if ($ok) {
        $passCount++;
        echo "PASS {$name}\n";
    } else {
        $failCount++;
        echo "FAIL {$name}" . ($detail !== '' ? " — {$detail}" : ''), "\n";
    }
}
function expectFailure(string $name, string $code, callable $fn): void
{
    try {
        $fn();
        check($name, false, 'no exception');
    } catch (LicenseFailure $e) {
        check($name, $e->errorCode() === $code, $e->errorCode());
    }
}

$key = base64_encode(random_bytes(SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES));
$cipher = new TokenCipher(['k1' => $key], 'k1');
$encrypted = $cipher->encrypt('secret-value');
check('TokenCipher：加解密往返', $cipher->decrypt($encrypted) === 'secret-value');
$tampered = $encrypted;
$tampered['ciphertext'][0] = $tampered['ciphertext'][0] === 'A' ? 'B' : 'A';
expectFailure('TokenCipher：密文篡改拒绝', 'E_TOKEN_DECRYPT_FAILED', static function () use ($cipher, $tampered): void {
    $cipher->decrypt($tampered);
});
$rotatedKeys = new TokenCipher(['k1' => $key, 'k2' => base64_encode(random_bytes(SODIUM_CRYPTO_AEAD_AES256GCM_KEYBYTES))], 'k2');
check('TokenCipher：旧 keyVersion 可解密', $rotatedKeys->decrypt($encrypted) === 'secret-value');

$qr = new TableQrService($pdo, $cipher);
$token1 = $qr->createOrRotate('S-H5', 1);
check('TableQR：重复读取保持同一张有效码', $qr->ensureActive('S-H5', 1) === $token1);
$row = $qr->resolve($token1);
check('TableQR：解析门店桌台', $row['shop_code'] === 'S-H5' && (int)$row['table_id'] === 1);
check('TableQR：合法重印可解密密文', $qr->plaintext((int)$row['id']) === $token1);

$sessions = new H5SessionService($pdo, $qr, 3600);
$session = $sessions->open($token1, true);
check('H5Session：QR token 创建会话', $session['sessionToken'] !== '' && $session['tableId'] === 1);
check(
    'H5Session：二维码返回绑定桌台详情',
    $session['table']['tableNo'] === 'A01'
        && $session['table']['area'] === '大厅'
        && $session['table']['status'] === '用餐中'
);
$token2 = $qr->createOrRotate('S-H5', 1);
check('TableQR：显式轮换后返回新码', $qr->ensureActive('S-H5', 1) === $token2);
expectFailure('TableQR：轮换后旧 QR 不能新建会话', 'E_TABLE_QR_INVALID', static function () use ($sessions, $token1): void {
    $sessions->open($token1, true);
});
check('H5Session：旧 session 仍在有效期内', $sessions->authenticate($session['sessionToken'])['table_id'] === 1);
check(
    'H5Session：预览不创建会话',
    $sessions->preview($token2)['table']['TableNo'] === 'A01'
        && (int)$pdo->query('SELECT COUNT(*) FROM tbl_h5_sessions')->fetchColumn() === 1
);

$bound = $sessions->bindCurrentOrder($session['sessionToken']);
check('H5Session：绑定已有订单和 orderKey', (int)$bound['order_id'] === 101 && $bound['order_key'] !== '');
check(
    'H5Session：同订单同 orderKey 可支付',
    (int)$sessions->authorizePayment($session['sessionToken'], 101, $bound['order_key'])['order_id'] === 101
);
expectFailure('H5Session：跨订单支付拒绝', 'E_H5_PAYMENT_FORBIDDEN', static function () use ($sessions, $session, $bound): void {
    $sessions->authorizePayment($session['sessionToken'], 102, $bound['order_key']);
});
expectFailure('H5Session：错误 orderKey 拒绝', 'E_H5_PAYMENT_FORBIDDEN', static function () use ($sessions, $session): void {
    $sessions->authorizePayment($session['sessionToken'], 101, str_repeat('f', 32));
});

$closedQr = $qr->createOrRotate('S-H5', 3);
$closedSession = $sessions->open($closedQr, true);
expectFailure('H5Session：已结账订单不能恢复', 'E_H5_ORDER_NOT_FOUND', static function () use ($sessions, $closedSession): void {
    $sessions->bindCurrentOrder($closedSession['sessionToken']);
});

$sessionId = (int)$bound['id'];
$pdo->exec("UPDATE tbl_h5_sessions SET status='expired',expires_at='2020-01-01 00:00:00' WHERE id={$sessionId}");
check('H5Session：清理过期会话', $sessions->cleanup(30) >= 1);

$limiter = new H5OpenRateLimiter($pdo, 60, 3, 10);
$rateToken = str_repeat('r', 64);
for ($i = 0; $i < 3; $i++) {
    $limiter->assertAllowed('192.0.2.10', $rateToken);
    $limiter->record('192.0.2.10', $rateToken, false, 'E_TABLE_QR_INVALID');
}
expectFailure('H5限频：同 IP + QR 失败达到阈值拒绝', 'E_H5_RATE_LIMITED', static function () use ($limiter, $rateToken): void {
    $limiter->assertAllowed('192.0.2.10', $rateToken);
});
$limiter->assertAllowed('192.0.2.10', str_repeat('s', 64));
check('H5限频：不同 QR 不受其他 subject 影响', true);
$pdo->exec("UPDATE tbl_h5_open_attempts SET attempted_at='2020-01-01 00:00:00'");
check('H5限频：过期审计可清理', $limiter->cleanup(7) >= 3);

echo "\n===== H5 SESSION PASS={$passCount} FAIL={$failCount} =====\n";
exit($failCount === 0 ? 0 : 1);
