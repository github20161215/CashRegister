<?php

declare(strict_types=1);

const LSF_ADMIN_ROOT = __DIR__ . '/..';

function env_or_default(string $key, string $default = ''): string
{
    $value = getenv($key);
    return $value === false || $value === '' ? $default : (string)$value;
}

$configFile = env_or_default('LSF_ADMIN_ENV_FILE', '/etc/lishoufu-admin/admin.env');
$fileConfig = [];
if (is_file($configFile)) {
    $parsed = parse_ini_file($configFile, false, INI_SCANNER_NORMAL);
    if (is_array($parsed)) {
        $fileConfig = $parsed;
    }
}

function config_value(string $key, string $default = ''): string
{
    global $fileConfig;
    $env = getenv($key);
    if ($env !== false && $env !== '') {
        return (string)$env;
    }
    return isset($fileConfig[$key]) && (string)$fileConfig[$key] !== ''
        ? (string)$fileConfig[$key]
        : $default;
}

$config = [
    'dataDir' => rtrim(config_value('LSF_ADMIN_DATA_DIR', '/var/lib/lishoufu-admin'), '/\\'),
    'downloadDir' => rtrim(config_value('LSF_ADMIN_DOWNLOAD_DIR', '/downloads'), '/\\'),
    'licenseKeyFile' => config_value('LSF_ADMIN_LICENSE_KEY_FILE', '/run/secrets/lishoufu-license/private.key'),
    'licenseKeyId' => config_value('LSF_ADMIN_LICENSE_KEY_ID', ''),
    'adminBaseUrl' => rtrim(config_value('LSF_ADMIN_BASE_URL', 'https://admin.zs-sy.com'), '/'),
    'downloadBaseUrl' => rtrim(config_value('LSF_ADMIN_DOWNLOAD_BASE_URL', 'https://download.zs-sy.com'), '/'),
    'sessionSecure' => config_value('LSF_ADMIN_SESSION_SECURE', '1') === '1',
];

if (!is_dir($config['dataDir']) && !mkdir($config['dataDir'], 0700, true) && !is_dir($config['dataDir'])) {
    throw new RuntimeException('Cannot create admin data directory');
}
$sessionDir = $config['dataDir'] . '/sessions';
if (!is_dir($sessionDir) && !mkdir($sessionDir, 0700, true) && !is_dir($sessionDir)) {
    throw new RuntimeException('Cannot create admin session directory');
}

$sessionOptions = [
    'name' => $config['sessionSecure'] ? '__Host-lsf_admin' : 'lsf_admin_dev',
    'cookie_path' => '/',
    'cookie_secure' => $config['sessionSecure'],
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict',
    'use_strict_mode' => true,
    'use_only_cookies' => true,
    'save_path' => $sessionDir,
];
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start($sessionOptions);
}

$databaseFile = $config['dataDir'] . '/admin.sqlite';
$pdo = new PDO('sqlite:' . $databaseFile, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('PRAGMA journal_mode=WAL');
$pdo->exec('PRAGMA busy_timeout=5000');
@chmod($databaseFile, 0600);

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $location): never
{
    header('Location: ' . $location, true, 303);
    exit;
}

function request_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
}

function csrf_token(): string
{
    if (!isset($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function verify_csrf(): void
{
    $token = $_POST['_csrf'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(419);
        exit('CSRF verification failed');
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($items) ? $items : [];
}

function current_user(PDO $pdo): ?array
{
    $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
    if (!$userId) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE id=? AND active=1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }
    return $user;
}

function require_login(PDO $pdo): array
{
    $user = current_user($pdo);
    if ($user === null) {
        redirect('/?action=login');
    }
    return $user;
}

function audit(PDO $pdo, ?int $actorId, string $action, string $targetType = '', string|int|null $targetId = null, array $details = []): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO admin_audit(actor_id,action,target_type,target_id,details_json,ip,user_agent,created_at)
         VALUES (?,?,?,?,?,?,?,?)'
    );
    $stmt->execute([
        $actorId,
        $action,
        $targetType,
        $targetId === null ? null : (string)$targetId,
        $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        request_ip(),
        substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
        gmdate('c'),
    ]);
}

return $config;
