<?php

declare(strict_types=1);

/**
 * OFF-04 HTTP matrix fixture helper (test-only).
 *
 * Subcommands:
 *   keygen   --out-dir=DIR
 *   x25519-keygen --out-dir=DIR
 *   recovery-recipient --private-key-file=FILE --signing-key-id=ID
 *            --x25519-public-key=B64 --key-id=vendor-recovery-v1 --out=FILE [--valid-until=ISO]
 *   clockkey --path=FILE [--key-id=clock-v1]
 *   seed     --dsn=DSN --user=U --pass=P --shop=SH-OFF04 [--h5-url=URL]
 *   set-h5-url --dsn=DSN --user=U --pass=P --shop=SH-OFF04 --value=URL|""
 *   env      --out=FILE --installation-id=ID --components-json=JSON
 *            --keys-json=JSON --key-file=FILE --state-file=FILE
 *            --data-dir=DIR --license-dir=DIR --db-dsn=DSN --db-user=U --db-pass=P
 *            [--initial-password-file=FILE] [--product-version=V]
 *   sign     --key-id=ID --private-key-file=FILE --payload-file=FILE --out=FILE
 */

$root = dirname(__DIR__);
$service = $root . '/backend-interface-yii2.0.55/services/license';
foreach (['LicenseFailure.php', 'LicenseCanonicalizer.php', 'LicenseIssuer.php', 'AtomicFile.php', 'ClockKey.php', 'Dpapi.php'] as $file) {
    require $service . '/' . $file;
}

use app\services\license\ClockKey;
use app\services\license\LicenseIssuer;

$command = $argv[1] ?? '';
$opts = [];
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--([a-z0-9-]+)=(.*)$/', $arg, $m)) $opts[$m[1]] = $m[2];
}
$need = static function (string $key) use ($opts): string {
    if (!isset($opts[$key]) || $opts[$key] === '') {
        fwrite(STDERR, "missing --{$key}\n");
        exit(2);
    }
    return (string)$opts[$key];
};

try {
    switch ($command) {
        case 'keygen':
            $outDir = $need('out-dir');
            if (!is_dir($outDir) && !mkdir($outDir, 0770, true) && !is_dir($outDir)) {
                throw new RuntimeException("cannot create {$outDir}");
            }
            $keypair = sodium_crypto_sign_keypair();
            $private = base64_encode(sodium_crypto_sign_secretkey($keypair));
            $public = base64_encode(sodium_crypto_sign_publickey($keypair));
            $keyId = 'off04-test-key';
            file_put_contents($outDir . '/private.key', $private . "\n");
            file_put_contents($outDir . '/public.key', $public . "\n");
            file_put_contents($outDir . '/public-keys.json', json_encode([$keyId => $public], JSON_UNESCAPED_SLASHES) . "\n");
            echo json_encode(['keyId' => $keyId, 'publicKey' => $public], JSON_UNESCAPED_SLASHES), "\n";
            break;

        case 'x25519-keygen':
            $outDir = $need('out-dir');
            if (!is_dir($outDir) && !mkdir($outDir, 0770, true) && !is_dir($outDir)) {
                throw new RuntimeException("cannot create {$outDir}");
            }
            $pair = sodium_crypto_box_keypair();
            file_put_contents($outDir . '/x25519-public.txt', base64_encode(sodium_crypto_box_publickey($pair)) . "\n");
            file_put_contents($outDir . '/x25519-private.txt', base64_encode(sodium_crypto_box_secretkey($pair)) . "\n");
            echo "X25519_KEYGEN_OK\n";
            break;

        case 'recovery-recipient':
            $private = base64_decode(trim((string)file_get_contents($need('private-key-file'))), true);
            if ($private === false || strlen($private) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                throw new RuntimeException('invalid Ed25519 signing private key');
            }
            $payload = [
                'documentType' => 'recovery-recipient',
                'version' => 1,
                'keyId' => (string)($opts['key-id'] ?? 'vendor-recovery-v1'),
                'x25519PublicKey' => $need('x25519-public-key'),
                'issuedAt' => gmdate('c'),
            ];
            if (isset($opts['valid-until']) && $opts['valid-until'] !== '') {
                $payload['validUntil'] = (string)$opts['valid-until'];
            }
            $envelope = LicenseIssuer::sign($payload, $need('signing-key-id'), base64_encode($private));
            file_put_contents($need('out'), json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
            echo "RECOVERY_RECIPIENT_SIGNED\n";
            break;

        case 'clockkey':
            $path = $need('path');
            $keyId = (string)($opts['key-id'] ?? 'clock-v1');
            ClockKey::storeProtected($path, ClockKey::generate(), $keyId);
            echo "CLOCK_KEY_WRITTEN {$path}\n";
            break;

        case 'clockstate':
            // Test/install fixture: create the initial HMAC clock.state.
            $key = ClockKey::load($need('key-path'));
            $installationId = $need('installation-id');
            $now = gmdate('Y-m-d\TH:i:s\Z');
            $doc = [
                'version' => 1,
                'keyId' => $key['keyId'],
                'installationId' => $installationId,
                'lastTrustedUtc' => $now,
                'maxSeenUtc' => $now,
                'anomalyCount' => 0,
                'updatedAt' => $now,
            ];
            $doc['hmac'] = base64_encode(hash_hmac(
                'sha256',
                \app\services\license\LicenseCanonicalizer::encode($doc),
                $key['key'],
                true
            ));
            if (!\app\services\license\AtomicFile::replace($need('path'), json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n")) {
                throw new RuntimeException('cannot write clock.state');
            }
            echo "CLOCK_STATE_WRITTEN {$need('path')}\n";
            break;

        case 'seed':
            $pdo = new PDO($need('dsn'), $need('user'), $need('pass'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $shop = $need('shop');
            $pdo->prepare('DELETE FROM tbl_cashiers WHERE shop_code=:shop')->execute([':shop' => $shop]);
            $pdo->prepare('DELETE FROM tbl_sys_shop_info WHERE shop_code=:shop')->execute([':shop' => $shop]);
            $pdo->prepare('INSERT INTO tbl_sys_shop_info(shop_name,shop_code,business_type,business_hours)
                VALUES(:name,:code,\'中餐\',\'00:00-23:59\')')
                ->execute([':name' => 'OFF-05 Test Shop', ':code' => $shop]);
            $now = gmdate('Y-m-d H:i:s');
            $h5Url = (string)($opts['h5-url'] ?? '');
            if ($h5Url !== '') {
                $pdo->prepare("INSERT INTO tbl_shop_settings(shop_code,skey,svalue,updated_at)
                    VALUES(:shop,'h5_order_url',:url,:now)
                    ON DUPLICATE KEY UPDATE svalue=VALUES(svalue),updated_at=VALUES(updated_at)")
                    ->execute([':shop' => $shop, ':url' => $h5Url, ':now' => $now]);
            }
            $pdo->prepare('DELETE FROM tbl_tables WHERE shop_code=:shop')->execute([':shop' => $shop]);
            $tableStmt = $pdo->prepare('INSERT INTO tbl_tables
                (shop_code,TableNo,Area,People,TableType,Bookable,Enabled,Status,OrderId)
                VALUES(:shop,:no,:area,4,\'方桌\',1,1,\'空闲\',0)');
            foreach ([['A01', '大厅'], ['A02', '大厅'], ['B01', '包间']] as [$tableNo, $area]) {
                $tableStmt->execute([':shop' => $shop, ':no' => $tableNo, ':area' => $area]);
            }
            $pdo->prepare('DELETE FROM tbl_device_binds WHERE machine_code=:machine')
                ->execute([':machine' => 'OFF04MACHINE']);
            $pdo->prepare('INSERT INTO tbl_device_binds
                (machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
                VALUES(:machine,:shop,\'01\',\'\',\'OFF-04 Test Device\',:now,\'正常\',:created)')
                ->execute([':machine' => 'OFF04MACHINE', ':shop' => $shop, ':now' => $now, ':created' => $now]);
            $pdo->prepare('DELETE FROM tbl_kds_devices WHERE device_code=:code')
                ->execute([':code' => 'OFF04-KDS']);
            $pdo->prepare('INSERT INTO tbl_kds_devices
                (shop_code,device_code,name,login_token,status,created_at,updated_at)
                VALUES(:shop,\'OFF04-KDS\',\'OFF-04 KDS\',\'off04-kds-token\',1,:now,:now)')
                ->execute([':shop' => $shop, ':now' => $now]);
            $expires = gmdate('Y-m-d H:i:s', time() + 86400 * 7);
            $hash = password_hash('TestPass123!', PASSWORD_DEFAULT);
            $initHash = password_hash('InitPass123!', PASSWORD_DEFAULT);
            $users = [
                ['OWNER', 'Owner', '老板', 'off04-owner-token', 0, $hash],
                ['MANAGER', 'Manager', '店长', 'off04-manager-token', 0, $hash],
                ['ADMIN', 'Admin', '管理员', 'off04-admin-token', 0, $hash],
                ['STAFF', 'Staff', '收银员', 'off04-staff-token', 0, $hash],
                ['ADMIN1', 'Admin One', '管理员', '', 1, $initHash],
            ];
            $stmt = $pdo->prepare('INSERT INTO tbl_cashiers
                (employee_no,name,phone,password_hash,role,shop_code,status,token,token_expires_at,must_change_password)
                VALUES(:no,:name,\'\',:hash,:role,:shop,\'正常\',:token,:expires,:must)');
            foreach ($users as [$no, $name, $role, $token, $must, $pwHash]) {
                $stmt->execute([
                    ':no' => $no, ':name' => $name, ':hash' => $pwHash, ':role' => $role,
                    ':shop' => $shop, ':token' => $token, ':expires' => $expires, ':must' => $must,
                ]);
            }
            echo json_encode(['shop' => $shop, 'tokens' => [
                'owner' => 'off04-owner-token', 'manager' => 'off04-manager-token',
                'admin' => 'off04-admin-token', 'staff' => 'off04-staff-token',
            ]], JSON_UNESCAPED_SLASHES), "\n";
            break;

        case 'set-h5-url':
            $pdo = new PDO($need('dsn'), $need('user'), $need('pass'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $shop = $need('shop');
            if (!array_key_exists('value', $opts)) {
                throw new RuntimeException('missing --value');
            }
            $value = (string)$opts['value'];
            if ($value === '') {
                $pdo->prepare("DELETE FROM tbl_shop_settings WHERE shop_code=:shop AND skey='h5_order_url'")
                    ->execute([':shop' => $shop]);
            } else {
                $pdo->prepare("INSERT INTO tbl_shop_settings(shop_code,skey,svalue,updated_at)
                    VALUES(:shop,'h5_order_url',:url,:now)
                    ON DUPLICATE KEY UPDATE svalue=VALUES(svalue),updated_at=VALUES(updated_at)")
                    ->execute([':shop' => $shop, ':url' => $value, ':now' => gmdate('Y-m-d H:i:s')]);
            }
            echo json_encode(['shop' => $shop, 'h5Url' => $value], JSON_UNESCAPED_SLASHES), "\n";
            break;

        case 'env':
            $keysJson = isset($opts['keys-file'])
                ? trim((string)file_get_contents($need('keys-file')))
                : $need('keys-json');
            $componentsJson = isset($opts['components-file'])
                ? trim((string)file_get_contents($need('components-file')))
                : $need('components-json');
            $values = [
                'DEPLOYMENT_MODE' => 'offline',
                'LICENSE_ENFORCEMENT' => '1',
                'LICENSE_INSTALLATION_ID' => $need('installation-id'),
                'LICENSE_PRODUCT_VERSION' => (string)($opts['product-version'] ?? '2026.10.31.1'),
                'LICENSE_PUBLIC_KEYS_JSON' => $keysJson,
                'LICENSE_FINGERPRINT_COMPONENTS_JSON' => $componentsJson,
                'LICENSE_QR_KEYS_JSON' => json_encode(['qr-v1' => base64_encode(random_bytes(32))], JSON_UNESCAPED_SLASHES),
                'LICENSE_QR_CURRENT_KEY' => 'qr-v1',
                'LICENSE_CLOCK_KEY_ID' => 'clock-v1',
                'LICENSE_CLOCK_KEY_FILE' => $need('key-file'),
                'LICENSE_CLOCK_STATE_FILE' => $need('state-file'),
                'LSF_LICENSE_DIR' => $need('license-dir'),
                'LSF_DATA_DIR' => $need('data-dir'),
                'DB_DSN' => $need('db-dsn'),
                'DB_USER' => $need('db-user'),
                'DB_PASS' => $need('db-pass'),
            ];
            if (isset($opts['initial-password-file'])) {
                $values['LSF_INITIAL_PASSWORD_FILE'] = (string)$opts['initial-password-file'];
            }
            $out = $need('out');
            $ini = '';
            foreach ($values as $key => $value) {
                $value = (string)$value;
                if (str_contains($value, "\r") || str_contains($value, "\n")) {
                    throw new RuntimeException("newline in {$key}");
                }
                $ini .= $key . '="' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"' . "\n";
            }
            if (file_put_contents($out, $ini, LOCK_EX) === false) {
                throw new RuntimeException("cannot write {$out}");
            }
            echo "ENV_WRITTEN {$out}\n";
            break;

        case 'sign':
            $privateFile = $need('private-key-file');
            $payloadFile = $need('payload-file');
            $private = base64_decode(trim((string)file_get_contents($privateFile)), true);
            $payload = json_decode((string)file_get_contents($payloadFile), true);
            if ($private === false || !is_array($payload)) {
                throw new RuntimeException('invalid signing input');
            }
            $envelope = LicenseIssuer::sign($payload, $need('key-id'), base64_encode($private));
            $out = $need('out');
            if (file_put_contents($out, json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n", LOCK_EX) === false) {
                throw new RuntimeException("cannot write {$out}");
            }
            echo "LICENSE_SIGNED {$out}\n";
            break;

        default:
            fwrite(STDERR, "unknown command: {$command}\n");
            exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FIXTURE_FAIL ' . $e->getMessage() . "\n");
    exit(1);
}
