<?php

declare(strict_types=1);

$config = require dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/LicenseSigner.php';

header("Permissions-Policy: camera=(), microphone=(), geolocation=()");

$user = current_user($pdo);
$action = (string)($_GET['action'] ?? 'dashboard');

function active_nav(string $expected, string $actual): string
{
    return $expected === $actual ? ' style="font-weight:700"' : '';
}

function render_page(string $title, ?array $user, string $content, string $action): never
{
    $flashes = take_flashes();
    header('Content-Type: text/html; charset=UTF-8');
    ?>
<!doctype html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h($title) ?> · 立收富业务管理后台</title>
  <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<?php if ($user !== null): ?>
<header class="topbar">
  <div class="brand">立收富业务管理后台</div>
  <nav>
    <a href="/?action=dashboard"<?= active_nav('dashboard', $action) ?>>总览</a>
    <a href="/?action=installations"<?= active_nav('installations', $action) ?>>安装实例</a>
    <a href="/?action=releases"<?= active_nav('releases', $action) ?>>发布包</a>
    <a href="/?action=audit"<?= active_nav('audit', $action) ?>>审计</a>
    <a href="/?action=password">修改密码</a>
    <span class="muted"><?= h($user['display_name']) ?></span>
    <form class="inline" method="post" action="/?action=logout">
      <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
      <button class="secondary" type="submit">退出</button>
    </form>
  </nav>
</header>
<?php endif; ?>
<main class="<?= $user === null ? 'login-wrap' : 'layout' ?>">
  <?php foreach ($flashes as $flash): ?>
    <div class="flash <?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
  <?php endforeach; ?>
  <?= $content ?>
</main>
</body>
</html>
<?php
    exit;
}

function state_badge(string $state): string
{
    return '<span class="mono">' . h($state) . '</span>';
}

if ($action === 'login') {
    if ($user !== null) {
        redirect('/?action=dashboard');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $since = gmdate('c', time() - 900);
        $rate = $pdo->prepare(
            'SELECT COUNT(*) FROM admin_login_attempts
             WHERE username=? AND ip=? AND success=0 AND attempted_at>=?'
        );
        $rate->execute([$username, request_ip(), $since]);
        if ((int)$rate->fetchColumn() >= 5) {
            flash('error', '登录失败次数过多，请 15 分钟后再试');
        } else {
            $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE username=? AND active=1');
            $stmt->execute([$username]);
            $candidate = $stmt->fetch();
            $ok = is_array($candidate) && password_verify($password, (string)$candidate['password_hash']);
            $pdo->prepare(
                'INSERT INTO admin_login_attempts(username,ip,success,attempted_at) VALUES(?,?,?,?)'
            )->execute([$username, request_ip(), $ok ? 1 : 0, gmdate('c')]);
            if ($ok) {
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int)$candidate['id'];
                $pdo->prepare('UPDATE admin_users SET last_login_at=?,updated_at=? WHERE id=?')
                    ->execute([gmdate('c'), gmdate('c'), (int)$candidate['id']]);
                audit($pdo, (int)$candidate['id'], 'login', 'admin_user', (int)$candidate['id']);
                redirect('/?action=dashboard');
            }
            flash('error', '用户名或密码错误');
        }
    }
    $content = <<<'HTML'
<section class="login-card">
  <h1>业务管理后台</h1>
  <p class="muted">仅限授权业务人员使用</p>
  <form method="post" action="/?action=login">
    <input type="hidden" name="_csrf" value="__CSRF__">
    <label for="username">用户名</label>
    <input id="username" name="username" autocomplete="username" required>
    <label for="password">密码</label>
    <input id="password" name="password" type="password" autocomplete="current-password" required>
    <div style="margin-top:18px"><button type="submit">登录</button></div>
  </form>
</section>
HTML;
    render_page('登录', null, str_replace('__CSRF__', h(csrf_token()), $content), $action);
}

$user = require_login($pdo);

if ((int)($user['must_change_password'] ?? 0) === 1
    && !in_array($action, ['password', 'logout'], true)) {
    flash('info', '首次登录必须先修改密码');
    redirect('/?action=password');
}

if ($action === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method not allowed');
    }
    verify_csrf();
    audit($pdo, (int)$user['id'], 'logout', 'admin_user', (int)$user['id']);
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool)$params['secure'], (bool)$params['httponly']);
    }
    session_destroy();
    redirect('/?action=login');
}

if ($action === 'dashboard') {
    $stats = [
        'installations' => (int)$pdo->query("SELECT COUNT(*) FROM admin_installations WHERE status='active'")->fetchColumn(),
        'licenses' => (int)$pdo->query('SELECT COUNT(*) FROM admin_licenses WHERE revoked_at IS NULL')->fetchColumn(),
        'tokens' => (int)$pdo->query("SELECT COUNT(*) FROM admin_download_tokens WHERE expires_at>='" . gmdate('c') . "' AND used_count<max_uses")->fetchColumn(),
    ];
    $recent = $pdo->query(
        'SELECT a.*,u.username FROM admin_audit a LEFT JOIN admin_users u ON u.id=a.actor_id
         ORDER BY a.id DESC LIMIT 12'
    )->fetchAll();
    ob_start();
    ?>
<h1>总览</h1>
<div class="grid">
  <div class="stat"><span class="muted">有效安装实例</span><strong><?= $stats['installations'] ?></strong></div>
  <div class="stat"><span class="muted">已签发许可证</span><strong><?= $stats['licenses'] ?></strong></div>
  <div class="stat"><span class="muted">有效下载链接</span><strong><?= $stats['tokens'] ?></strong></div>
</div>
<section class="card" style="margin-top:18px">
  <h2>最近操作</h2>
  <table>
    <thead><tr><th>时间</th><th>用户</th><th>动作</th><th>对象</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $row): ?>
      <tr>
        <td><?= h($row['created_at']) ?></td>
        <td><?= h($row['username'] ?: '—') ?></td>
        <td><?= h($row['action']) ?></td>
        <td><?= h(trim(($row['target_type'] ?? '') . ' ' . ($row['target_id'] ?? ''))) ?></td>
        <td class="mono"><?= h($row['ip']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php
    render_page('总览', $user, (string)ob_get_clean(), $action);
}

if ($action === 'installations') {
    $rows = $pdo->query(
        'SELECT i.*,
                (SELECT COUNT(*) FROM admin_licenses l WHERE l.installation_pk=i.id AND l.revoked_at IS NULL) license_count,
                (SELECT MAX(issued_at) FROM admin_licenses l WHERE l.installation_pk=i.id) last_issued_at
         FROM admin_installations i ORDER BY i.id DESC'
    )->fetchAll();
    ob_start();
    ?>
<div class="actions" style="justify-content:space-between">
  <h1>安装实例</h1>
  <a class="button" href="/?action=installation-new">新增安装实例</a>
</div>
<section class="card">
  <table>
    <thead><tr><th>客户</th><th>安装 ID</th><th>门店</th><th>许可证号</th><th>签发次数</th><th>最后签发</th><th>操作</th></tr></thead>
    <tbody>
    <?php if ($rows === []): ?>
      <tr><td colspan="7" class="muted">还没有安装实例</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $row): ?>
      <tr>
        <td><?= h($row['customer_name']) ?></td>
        <td class="mono"><?= h($row['installation_id']) ?></td>
        <td><?= h($row['shop_code']) ?></td>
        <td class="mono"><?= h($row['license_no']) ?></td>
        <td><?= (int)$row['license_count'] ?></td>
        <td><?= h($row['last_issued_at'] ?: '—') ?></td>
        <td><a href="/?action=installation&id=<?= (int)$row['id'] ?>">查看</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php
    render_page('安装实例', $user, (string)ob_get_clean(), $action);
}

if ($action === 'installation-new' || $action === 'installation') {
    $installation = null;
    $licenses = [];
    if ($action === 'installation') {
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) {
            http_response_code(404);
            exit('Installation not found');
        }
        $stmt = $pdo->prepare('SELECT * FROM admin_installations WHERE id=?');
        $stmt->execute([$id]);
        $installation = $stmt->fetch();
        if (!$installation) {
            http_response_code(404);
            exit('Installation not found');
        }
        $stmt = $pdo->prepare(
            'SELECT l.*,u.username FROM admin_licenses l LEFT JOIN admin_users u ON u.id=l.issued_by
             WHERE l.installation_pk=? ORDER BY l.sequence DESC'
        );
        $stmt->execute([$id]);
        $licenses = $stmt->fetchAll();
    }
    $isEdit = $installation !== null;
    ob_start();
    ?>
<div class="actions" style="justify-content:space-between">
  <h1><?= $isEdit ? '安装实例详情' : '新增安装实例' ?></h1>
  <a class="button secondary" href="/?action=installations">返回列表</a>
</div>
<?php if (!$isEdit): ?>
<section class="card">
  <h2>从许可证申请码导入</h2>
  <p class="muted">在测试机 Boss 端点击“生成申请码”后，把复制的内容粘贴到这里。</p>
  <form method="post" action="/?action=installation-import">
    <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
    <div class="form-grid">
      <div>
        <label>客户名称</label>
        <input name="customer_name" required maxlength="120">
      </div>
      <div>
        <label>联系电话</label>
        <input name="contact_phone" maxlength="40">
      </div>
      <div class="full">
        <label>许可证申请码</label>
        <textarea name="request_code" required maxlength="8192" class="mono"></textarea>
      </div>
      <div class="full">
        <label>备注</label>
        <textarea name="notes" maxlength="2000"></textarea>
      </div>
    </div>
    <div style="margin-top:16px"><button type="submit">解析并创建安装实例</button></div>
  </form>
</section>
<section class="card">
  <h2>手动录入</h2>
<?php endif; ?>
<section class="card">
  <form method="post" action="/?action=installation-save">
    <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="id" value="<?= (int)($installation['id'] ?? 0) ?>">
    <div class="form-grid">
      <div>
        <label>客户名称</label>
        <input name="customer_name" required maxlength="120" value="<?= h($installation['customer_name'] ?? '') ?>">
      </div>
      <div>
        <label>联系电话</label>
        <input name="contact_phone" maxlength="40" value="<?= h($installation['contact_phone'] ?? '') ?>">
      </div>
      <div>
        <label>安装 ID</label>
        <input name="installation_id" required maxlength="80" class="mono" value="<?= h($installation['installation_id'] ?? '') ?>" <?= $isEdit ? 'readonly' : '' ?>>
      </div>
      <div>
        <label>门店编号</label>
        <input name="shop_code" maxlength="40" value="<?= h($installation['shop_code'] ?? '') ?>">
      </div>
      <div class="full">
        <label>machineGuid SHA-256</label>
        <input name="machine_guid" required pattern="[A-Fa-f0-9]{64}" class="mono" value="<?= h($installation['machine_guid'] ?? '') ?>">
      </div>
      <div class="full">
        <label>systemVolume SHA-256</label>
        <input name="system_volume" required pattern="[A-Fa-f0-9]{64}" class="mono" value="<?= h($installation['system_volume'] ?? '') ?>">
      </div>
      <div class="full">
        <label>baseboardUuid SHA-256</label>
        <input name="baseboard_uuid" required pattern="[A-Fa-f0-9]{64}" class="mono" value="<?= h($installation['baseboard_uuid'] ?? '') ?>">
      </div>
      <div class="full">
        <label>备注</label>
        <textarea name="notes" maxlength="2000"><?= h($installation['notes'] ?? '') ?></textarea>
      </div>
    </div>
    <div style="margin-top:16px"><button type="submit">保存</button></div>
  </form>
</section>
<?php if (!$isEdit): ?></section><?php endif; ?>
<?php if ($isEdit): ?>
<section class="card">
  <h2>签发许可证</h2>
  <p class="muted">每次签发都会自动递增 sequence；安装 ID、硬件指纹和许可证号保持不变。</p>
  <form method="post" action="/?action=license-issue">
    <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="installation_pk" value="<?= (int)$installation['id'] ?>">
    <div class="form-grid">
      <div>
        <label>扫码点餐</label>
        <select name="scan_order">
          <option value="1">启用</option>
          <option value="0">不启用</option>
        </select>
      </div>
      <div>
        <label>平板点餐席位</label>
        <input type="number" name="tablet_seats" min="0" max="100" value="1">
      </div>
      <div>
        <label>KDS 席位</label>
        <input type="number" name="kds_seats" min="0" max="100" value="1">
      </div>
      <div>
        <label>签名 keyId</label>
        <input value="<?= h($config['licenseKeyId']) ?>" readonly class="mono">
      </div>
    </div>
    <div style="margin-top:16px"><button type="submit">生成并保存许可证</button></div>
  </form>
</section>
<section class="card">
  <h2>许可证历史</h2>
  <table>
    <thead><tr><th>Sequence</th><th>签发时间</th><th>keyId</th><th>SHA-256</th><th>操作人</th><th>文件</th></tr></thead>
    <tbody>
    <?php if ($licenses === []): ?>
      <tr><td colspan="6" class="muted">尚未签发</td></tr>
    <?php endif; ?>
    <?php foreach ($licenses as $license): ?>
      <tr>
        <td><?= (int)$license['sequence'] ?></td>
        <td><?= h($license['issued_at']) ?></td>
        <td class="mono"><?= h($license['key_id']) ?></td>
        <td class="mono"><?= h($license['sha256']) ?></td>
        <td><?= h($license['username'] ?: '—') ?></td>
        <td><a href="/?action=license-download&id=<?= (int)$license['id'] ?>">下载 .lic</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>
<?php
    render_page($isEdit ? '安装实例详情' : '新增安装实例', $user, (string)ob_get_clean(), $action);
}

if ($action === 'installation-import') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method not allowed');
    }
    verify_csrf();
    $customerName = trim((string)($_POST['customer_name'] ?? ''));
    $phone = trim((string)($_POST['contact_phone'] ?? ''));
    $notes = trim((string)($_POST['notes'] ?? ''));
    $requestCode = preg_replace('/\s+/', '', (string)($_POST['request_code'] ?? ''));
    if ($customerName === '' || strlen($customerName) > 120) {
        flash('error', '客户名称不能为空且不能超过 120 个字符');
        redirect('/?action=installation-new');
    }
    if ($requestCode === '' || strlen($requestCode) > 8192) {
        flash('error', '申请码为空或长度异常');
        redirect('/?action=installation-new');
    }
    $decoded = base64_decode($requestCode, true);
    if ($decoded === false) {
        flash('error', '申请码不是有效的 Base64 内容');
        redirect('/?action=installation-new');
    }
    $request = json_decode($decoded, true);
    if (!is_array($request)) {
        flash('error', '申请码中的 JSON 无法解析');
        redirect('/?action=installation-new');
    }
    $installationId = trim((string)($request['installationId'] ?? ''));
    $fingerprint = $request['hardwareFingerprint'] ?? null;
    $components = is_array($fingerprint) ? ($fingerprint['components'] ?? null) : null;
    if (preg_match('/^[A-Za-z0-9._-]{6,80}$/', $installationId) !== 1
        || ($request['deploymentMode'] ?? '') !== 'offline'
        || (int)($request['catalogVersion'] ?? 0) !== 1
        || !is_array($components)) {
        flash('error', '申请码格式或环境标识不正确');
        redirect('/?action=installation-new');
    }
    $machineGuid = strtolower((string)($components['machineGuid'] ?? ''));
    $systemVolume = strtolower((string)($components['systemVolume'] ?? ''));
    $baseboardUuid = strtolower((string)($components['baseboardUuid'] ?? ''));
    foreach ([$machineGuid, $systemVolume, $baseboardUuid] as $component) {
        if (preg_match('/^[a-f0-9]{64}$/', $component) !== 1) {
            flash('error', '申请码中的硬件指纹不完整');
            redirect('/?action=installation-new');
        }
    }
    $stmt = $pdo->prepare('SELECT id FROM admin_installations WHERE installation_id=?');
    $stmt->execute([$installationId]);
    $existingId = (int)($stmt->fetchColumn() ?: 0);
    if ($existingId > 0) {
        audit($pdo, (int)$user['id'], 'installation_import_existing', 'installation', $existingId, [
            'installationId' => $installationId,
        ]);
        flash('info', '该安装实例已存在，可直接签发许可证');
        redirect('/?action=installation&id=' . $existingId);
    }
    $now = gmdate('c');
    $licenseNo = 'LSF-OFF-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_installations
             (installation_id,license_no,customer_name,contact_phone,shop_code,
              machine_guid,system_volume,baseboard_uuid,status,notes,created_by,created_at,updated_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $installationId, $licenseNo, $customerName, $phone, '',
            $machineGuid, $systemVolume, $baseboardUuid, 'active', $notes,
            (int)$user['id'], $now, $now,
        ]);
        $newId = (int)$pdo->lastInsertId();
        audit($pdo, (int)$user['id'], 'installation_import', 'installation', $newId, [
            'installationId' => $installationId,
            'requestedAt' => (string)($request['requestedAt'] ?? ''),
        ]);
        flash('success', '申请码解析成功，许可证号：' . $licenseNo);
        redirect('/?action=installation&id=' . $newId);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            flash('error', '安装 ID 已存在，请返回列表查看');
            redirect('/?action=installation-new');
        }
        throw $e;
    }
}

if ($action === 'installation-save') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method not allowed');
    }
    verify_csrf();
    $id = (int)($_POST['id'] ?? 0);
    $customerName = trim((string)($_POST['customer_name'] ?? ''));
    $phone = trim((string)($_POST['contact_phone'] ?? ''));
    $installationId = trim((string)($_POST['installation_id'] ?? ''));
    $shopCode = trim((string)($_POST['shop_code'] ?? ''));
    $machineGuid = strtolower(trim((string)($_POST['machine_guid'] ?? '')));
    $systemVolume = strtolower(trim((string)($_POST['system_volume'] ?? '')));
    $baseboardUuid = strtolower(trim((string)($_POST['baseboard_uuid'] ?? '')));
    $notes = trim((string)($_POST['notes'] ?? ''));

    if ($customerName === '' || strlen($customerName) > 120) {
        flash('error', '客户名称不能为空且不能超过 120 个字符');
        redirect($id > 0 ? '/?action=installation&id=' . $id : '/?action=installation-new');
    }
    if (preg_match('/^[A-Za-z0-9._-]{6,80}$/', $installationId) !== 1) {
        flash('error', '安装 ID 格式不正确');
        redirect($id > 0 ? '/?action=installation&id=' . $id : '/?action=installation-new');
    }
    foreach ([$machineGuid, $systemVolume, $baseboardUuid] as $fingerprint) {
        if (preg_match('/^[a-f0-9]{64}$/', $fingerprint) !== 1) {
            flash('error', '三个硬件指纹都必须是 64 位 SHA-256');
            redirect($id > 0 ? '/?action=installation&id=' . $id : '/?action=installation-new');
        }
    }
    $now = gmdate('c');
    try {
        if ($id > 0) {
            $stmt = $pdo->prepare(
                'UPDATE admin_installations SET customer_name=?,contact_phone=?,shop_code=?,
                 machine_guid=?,system_volume=?,baseboard_uuid=?,notes=?,updated_at=? WHERE id=?'
            );
            $stmt->execute([$customerName, $phone, $shopCode, $machineGuid, $systemVolume, $baseboardUuid, $notes, $now, $id]);
            audit($pdo, (int)$user['id'], 'installation_update', 'installation', $id);
            flash('success', '安装实例已更新');
            redirect('/?action=installation&id=' . $id);
        }
        $licenseNo = 'LSF-OFF-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $stmt = $pdo->prepare(
            'INSERT INTO admin_installations
             (installation_id,license_no,customer_name,contact_phone,shop_code,
              machine_guid,system_volume,baseboard_uuid,status,notes,created_by,created_at,updated_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $installationId, $licenseNo, $customerName, $phone, $shopCode,
            $machineGuid, $systemVolume, $baseboardUuid, 'active', $notes,
            (int)$user['id'], $now, $now,
        ]);
        $newId = (int)$pdo->lastInsertId();
        audit($pdo, (int)$user['id'], 'installation_create', 'installation', $newId, ['installationId' => $installationId]);
        flash('success', '安装实例已创建，许可证号：' . $licenseNo);
        redirect('/?action=installation&id=' . $newId);
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            flash('error', '安装 ID 已存在');
            redirect('/?action=installation-new');
        }
        throw $e;
    }
}

if ($action === 'license-issue') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method not allowed');
    }
    verify_csrf();
    $installationPk = (int)($_POST['installation_pk'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM admin_installations WHERE id=? AND status='active'");
    $stmt->execute([$installationPk]);
    $installation = $stmt->fetch();
    if (!$installation) {
        http_response_code(404);
        exit('Installation not found');
    }
    $scanOrder = ($_POST['scan_order'] ?? '0') === '1';
    $tabletSeats = max(0, min(100, (int)($_POST['tablet_seats'] ?? 0)));
    $kdsSeats = max(0, min(100, (int)($_POST['kds_seats'] ?? 0)));
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT COALESCE(MAX(sequence),0)+1 FROM admin_licenses WHERE installation_pk=?');
        $stmt->execute([$installationPk]);
        $sequence = (int)$stmt->fetchColumn();
        $validFrom = gmdate('Y-m-d');
        $entitlements = [[
            'code' => 'base.lifetime',
            'billingMode' => 'perpetual',
            'quantity' => 1,
            'validFrom' => $validFrom,
            'validUntil' => null,
            'status' => 'active',
        ]];
        if ($scanOrder) {
            $entitlements[] = [
                'code' => 'scan_order',
                'billingMode' => 'annual_subscription',
                'quantity' => 1,
                'validFrom' => $validFrom,
                'validUntil' => null,
                'status' => 'active',
            ];
        }
        if ($tabletSeats > 0) {
            $entitlements[] = [
                'code' => 'tablet_seat',
                'billingMode' => 'perpetual_device',
                'quantity' => $tabletSeats,
                'validFrom' => $validFrom,
                'validUntil' => null,
                'status' => 'active',
            ];
        }
        if ($kdsSeats > 0) {
            $entitlements[] = [
                'code' => 'kds_seat',
                'billingMode' => 'perpetual_device',
                'quantity' => $kdsSeats,
                'validFrom' => $validFrom,
                'validUntil' => null,
                'status' => 'active',
            ];
        }
        $payload = [
            'licenseNo' => (string)$installation['license_no'],
            'deploymentMode' => 'offline',
            'customerName' => (string)$installation['customer_name'],
            'shopCode' => (string)($installation['shop_code'] ?? ''),
            'installationId' => (string)$installation['installation_id'],
            'hardwareFingerprint' => [
                'version' => 1,
                'algorithm' => 'sha256',
                'matchMin' => 2,
                'components' => [
                    'machineGuid' => (string)$installation['machine_guid'],
                    'systemVolume' => (string)$installation['system_volume'],
                    'baseboardUuid' => (string)$installation['baseboard_uuid'],
                ],
            ],
            'status' => 'active',
            'sequence' => $sequence,
            'issuedAt' => gmdate(DATE_ATOM),
            'catalogVersion' => 1,
            'software' => [
                'licenseType' => 'lifetime',
                'upgradeMode' => 'lifetime',
            ],
            'entitlements' => $entitlements,
        ];
        $signer = new LicenseSigner($config['licenseKeyId'], $config['licenseKeyFile']);
        $envelope = $signer->sign($payload);
        $json = json_encode(
            $envelope,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
        $safeInstallation = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$installation['installation_id']);
        $dir = $config['dataDir'] . '/licenses/' . $safeInstallation;
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create license directory');
        }
        $filename = $installation['license_no'] . '-sequence-' . $sequence . '.lic';
        $file = $dir . '/' . $filename;
        if (file_put_contents($file, $json, LOCK_EX) === false) {
            throw new RuntimeException('Cannot write license file');
        }
        @chmod($file, 0600);
        $sha256 = hash_file('sha256', $file);
        $stmt = $pdo->prepare(
            'INSERT INTO admin_licenses
             (installation_pk,license_no,sequence,key_id,entitlements_json,license_json,
              file_path,sha256,issued_by,issued_at)
             VALUES(?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $installationPk,
            $installation['license_no'],
            $sequence,
            $config['licenseKeyId'],
            json_encode($entitlements, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $json,
            $file,
            $sha256,
            (int)$user['id'],
            gmdate('c'),
        ]);
        $licenseId = (int)$pdo->lastInsertId();
        audit($pdo, (int)$user['id'], 'license_issue', 'license', $licenseId, [
            'installationId' => $installation['installation_id'],
            'sequence' => $sequence,
            'sha256' => $sha256,
        ]);
        $pdo->commit();
        flash('success', '许可证已签发，sequence=' . $sequence);
        redirect('/?action=installation&id=' . $installationPk);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('license issue failed: ' . $e->getMessage());
        flash('error', '许可证签发失败：' . $e->getMessage());
        redirect('/?action=installation&id=' . $installationPk);
    }
}

if ($action === 'license-download') {
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    $stmt = $pdo->prepare('SELECT * FROM admin_licenses WHERE id=?');
    $stmt->execute([$id ?: 0]);
    $license = $stmt->fetch();
    if (!$license || !is_file((string)$license['file_path'])) {
        http_response_code(404);
        exit('License not found');
    }
    $licenseRoot = realpath($config['dataDir'] . '/licenses');
    $file = realpath((string)$license['file_path']);
    if ($licenseRoot === false || $file === false || !str_starts_with($file, $licenseRoot . DIRECTORY_SEPARATOR)) {
        http_response_code(404);
        exit('License not found');
    }
    audit($pdo, (int)$user['id'], 'license_download', 'license', (int)$license['id']);
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . basename($file) . '"');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

if ($action === 'releases') {
    $files = [];
    $downloadRoot = realpath($config['downloadDir']);
    if ($downloadRoot !== false && is_dir($downloadRoot)) {
        foreach (scandir($downloadRoot) ?: [] as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $full = $downloadRoot . DIRECTORY_SEPARATOR . $name;
            if (!is_file($full) || is_link($full)) {
                continue;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, ['exe', 'zip', 'msi', '7z'], true)) {
                continue;
            }
            $files[] = [
                'name' => $name,
                'size' => filesize($full),
                'mtime' => filemtime($full),
            ];
        }
    }
    usort($files, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
    ob_start();
    ?>
<h1>发布包与受控下载</h1>
<section class="card">
  <p class="muted">文件来自服务器 <span class="mono"><?= h($config['downloadDir']) ?></span>。外部不能直接列目录，下载链接由后台生成。</p>
  <table>
    <thead><tr><th>文件</th><th>大小</th><th>更新时间</th><th>校验</th><th>生成下载链接</th></tr></thead>
    <tbody>
    <?php if ($files === []): ?>
      <tr><td colspan="5" class="muted">尚无发布包</td></tr>
    <?php endif; ?>
    <?php foreach ($files as $file): ?>
      <tr>
        <td class="mono"><?= h($file['name']) ?></td>
        <td><?= h(number_format($file['size'] / 1024 / 1024, 2)) ?> MiB</td>
        <td><?= h(gmdate('Y-m-d H:i:s', $file['mtime'])) ?> UTC</td>
        <td>
          <form method="post" action="/?action=release-hash">
            <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="file" value="<?= h($file['name']) ?>">
            <button class="secondary" type="submit">计算 SHA-256</button>
          </form>
        </td>
        <td>
          <form method="post" action="/?action=download-token">
            <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="file" value="<?= h($file['name']) ?>">
            <div style="display:flex;gap:6px">
              <input name="minutes" type="number" min="5" max="1440" value="60" style="width:90px">
              <button type="submit">生成</button>
            </div>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php
    render_page('发布包', $user, (string)ob_get_clean(), $action);
}

function safe_release_path(string $downloadDir, string $fileName): ?string
{
    if ($fileName === '' || basename($fileName) !== $fileName) {
        return null;
    }
    $root = realpath($downloadDir);
    $file = realpath($downloadDir . '/' . $fileName);
    if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
        return null;
    }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return in_array($ext, ['exe', 'zip', 'msi', '7z'], true) ? $file : null;
}

if ($action === 'release-hash') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method not allowed');
    }
    verify_csrf();
    $fileName = (string)($_POST['file'] ?? '');
    $file = safe_release_path($config['downloadDir'], $fileName);
    if ($file === null) {
        flash('error', '发布包不存在');
    } else {
        $hash = hash_file('sha256', $file);
        audit($pdo, (int)$user['id'], 'release_hash', 'release', $fileName, ['sha256' => $hash]);
        flash('info', $fileName . ' SHA-256: ' . $hash);
    }
    redirect('/?action=releases');
}

if ($action === 'download-token') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method not allowed');
    }
    verify_csrf();
    $fileName = (string)($_POST['file'] ?? '');
    $file = safe_release_path($config['downloadDir'], $fileName);
    $minutes = max(5, min(1440, (int)($_POST['minutes'] ?? 60)));
    if ($file === null) {
        flash('error', '发布包不存在');
        redirect('/?action=releases');
    }
    $token = bin2hex(random_bytes(32));
    $stmt = $pdo->prepare(
        'INSERT INTO admin_download_tokens
         (token_hash,file_name,display_name,created_by,expires_at,max_uses,used_count,created_at)
         VALUES(?,?,?,?,?,20,0,?)'
    );
    $stmt->execute([
        hash('sha256', $token),
        $fileName,
        $fileName,
        (int)$user['id'],
        gmdate('c', time() + $minutes * 60),
        gmdate('c'),
    ]);
    $tokenId = (int)$pdo->lastInsertId();
    audit($pdo, (int)$user['id'], 'download_token_create', 'download_token', $tokenId, [
        'file' => $fileName,
        'minutes' => $minutes,
    ]);
    $url = $config['downloadBaseUrl'] . '/index.php?token=' . $token;
    ob_start();
    ?>
<h1>下载链接已生成</h1>
<section class="card">
  <p>文件：<span class="mono"><?= h($fileName) ?></span></p>
  <p>有效期：<?= $minutes ?> 分钟；最多下载 20 次。</p>
  <div class="token-box mono"><?= h($url) ?></div>
  <p class="actions" style="margin-top:16px">
    <a class="button" href="<?= h($url) ?>">立即下载</a>
    <a class="button secondary" href="/?action=releases">返回发布包</a>
  </p>
</section>
<?php
    render_page('下载链接', $user, (string)ob_get_clean(), 'releases');
}

if ($action === 'password') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $current = (string)($_POST['current_password'] ?? '');
        $new = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        if (!password_verify($current, (string)$user['password_hash'])) {
            flash('error', '当前密码不正确');
        } elseif (strlen($new) < 12) {
            flash('error', '新密码至少 12 个字符');
        } elseif ($new !== $confirm) {
            flash('error', '两次输入的新密码不一致');
        } else {
            $pdo->prepare('UPDATE admin_users SET password_hash=?,must_change_password=0,updated_at=? WHERE id=?')
                ->execute([password_hash($new, PASSWORD_DEFAULT), gmdate('c'), (int)$user['id']]);
            session_regenerate_id(true);
            audit($pdo, (int)$user['id'], 'password_change', 'admin_user', (int)$user['id']);
            flash('success', '密码已更新');
            redirect('/?action=password');
        }
    }
    ob_start();
    ?>
<h1>修改密码</h1>
<section class="card">
  <form method="post" action="/?action=password">
    <input type="hidden" name="_csrf" value="<?= h(csrf_token()) ?>">
    <label>当前密码</label>
    <input type="password" name="current_password" autocomplete="current-password" required>
    <label>新密码</label>
    <input type="password" name="new_password" minlength="12" autocomplete="new-password" required>
    <label>确认新密码</label>
    <input type="password" name="confirm_password" minlength="12" autocomplete="new-password" required>
    <div style="margin-top:16px"><button type="submit">更新密码</button></div>
  </form>
</section>
<?php
    render_page('修改密码', $user, (string)ob_get_clean(), $action);
}

if ($action === 'audit') {
    $rows = $pdo->query(
        'SELECT a.*,u.username FROM admin_audit a LEFT JOIN admin_users u ON u.id=a.actor_id
         ORDER BY a.id DESC LIMIT 300'
    )->fetchAll();
    ob_start();
    ?>
<h1>审计日志</h1>
<section class="card">
  <table>
    <thead><tr><th>时间</th><th>用户</th><th>动作</th><th>对象</th><th>详情</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $row): ?>
      <tr>
        <td><?= h($row['created_at']) ?></td>
        <td><?= h($row['username'] ?: '—') ?></td>
        <td><?= h($row['action']) ?></td>
        <td class="mono"><?= h(trim(($row['target_type'] ?? '') . ' ' . ($row['target_id'] ?? ''))) ?></td>
        <td class="mono"><?= h($row['details_json'] ?? '') ?></td>
        <td class="mono"><?= h($row['ip']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php
    render_page('审计日志', $user, (string)ob_get_clean(), $action);
}

http_response_code(404);
render_page('未找到', $user, '<section class="card"><h1>页面不存在</h1><p><a href="/">返回总览</a></p></section>', '');
