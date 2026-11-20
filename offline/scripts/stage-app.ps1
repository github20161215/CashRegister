param(
    [string]$RepoRoot = "",
    [string]$CashierPublish = ""
)

$ErrorActionPreference = "Stop"
if ($RepoRoot -eq "") { $RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot) }
if ($CashierPublish -eq "") { $CashierPublish = Join-Path $RepoRoot "work/cashier-publish" }
$Stage = Join-Path $RepoRoot "offline/staging"
$Server = Join-Path $Stage "server"
$Web = Join-Path $Stage "web"
$Cashier = Join-Path $Stage "cashier"

function Remove-AnyPath([string]$Path) {
    # Get-Item still returns a dangling junction; Test-Path may not.
    $item = Get-Item -Force -LiteralPath $Path -ErrorAction SilentlyContinue
    if ($null -eq $item) { return }
    if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
        & cmd.exe /c rmdir "$Path"
        if ($LASTEXITCODE -ne 0) { throw "Cannot remove reparse point: $Path" }
    } else {
        Remove-Item -Recurse -Force -LiteralPath $Path
    }
}

# Remove the uploads junction before deleting the backend tree; recursive
# deletion must never follow a link into ProgramData.
$uploadsLink = Join-Path $Server "backend/web/uploads"
$uploadsItem = Get-Item -Force -LiteralPath $uploadsLink -ErrorAction SilentlyContinue
if ($uploadsItem -and (($uploadsItem.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0)) {
    & cmd.exe /c rmdir "$uploadsLink"
    if ($LASTEXITCODE -ne 0) { throw "Cannot remove uploads junction: $uploadsLink" }
}

foreach ($p in @(
    (Join-Path $Server "backend"), (Join-Path $Server "shared"),
    (Join-Path $Web "h5"), (Join-Path $Web "boss"),
    (Join-Path $Web "kds"), (Join-Path $Web "waiter"), (Join-Path $Cashier "win10")
)) { Remove-AnyPath $p }

New-Item -ItemType Directory -Force -Path $Server, $Web, $Cashier,
    (Join-Path $Server "migrations"), (Join-Path $Cashier "webview2") | Out-Null

$backendSrc = Join-Path $RepoRoot "backend-interface-yii2.0.55"
$backendDst = Join-Path $Server "backend"
robocopy $backendSrc $backendDst /E /XJ /R:1 /W:1 `
    /XD runtime tests scripts .git node_modules web\assets web\uploads dbBAK migrations `
    /XF db.php db.local.php db_export.php oplog_maintenance.php _q.php c3.php requirements.php .env .env.* *.key *.pem *.p12 *.pfx *.log
if ($LASTEXITCODE -ge 8) { throw "robocopy backend failed: $LASTEXITCODE" }
Remove-AnyPath (Join-Path $backendDst "web\uploads")
Copy-Item (Join-Path $backendDst "config/db.example.php") (Join-Path $backendDst "config/db.php") -Force
Remove-Item (Join-Path $backendDst "config/db.example.php") -Force

# License catalogs live outside the Yii backend in the repo but must sit at
# <install>\server\shared\license for config/license.php in the installed tree.
$sharedLicenseDst = Join-Path $Server "shared/license"
New-Item -ItemType Directory -Force -Path $sharedLicenseDst | Out-Null
Copy-Item (Join-Path $RepoRoot "shared/license/license-features-v1.json") $sharedLicenseDst -Force
Copy-Item (Join-Path $RepoRoot "shared/license/route-catalog-v1.json") $sharedLicenseDst -Force

# The backend validates locale-driven routes against shared/i18n/locales.json.
# The file lives outside the Yii backend, so package it explicitly.
$sharedI18nSrc = Join-Path $RepoRoot "shared/i18n"
$sharedI18nDst = Join-Path $Server "shared/i18n"
New-Item -ItemType Directory -Force -Path $sharedI18nDst | Out-Null
robocopy $sharedI18nSrc $sharedI18nDst /E /XJ /R:1 /W:1 /XF *.log
if ($LASTEXITCODE -ge 8) { throw "robocopy shared/i18n failed: $LASTEXITCODE" }

# Vendor public keys are not committed; the authorized packaging step places
# them at offline/license/public-keys.json. Copy it into the staged install
# root when present (initialize-instance.php fails closed without it).
$publicKeysSrc = Join-Path $RepoRoot "offline/license/public-keys.json"
if (Test-Path $publicKeysSrc) {
    $licenseDst = Join-Path $Server "license"
    New-Item -ItemType Directory -Force -Path $licenseDst | Out-Null
    Copy-Item $publicKeysSrc (Join-Path $licenseDst "public-keys.json") -Force
}

$webMap = @{
    "h5" = "uniapp-h5/dist/build/h5"
    "boss" = "uniapp-boss/dist/build/h5"
    "kds" = "uniapp-kds/dist/build/h5"
    "waiter" = "uniapp-waiter/dist/build/h5"
}
foreach ($name in $webMap.Keys) {
    $src = Join-Path $RepoRoot $webMap[$name]
    if (-not (Test-Path $src)) { throw "Missing web build: $src" }
    $dst = Join-Path $Web $name
    New-Item -ItemType Directory -Force -Path $dst | Out-Null
    robocopy $src $dst /E /XJ /R:1 /W:1 /XF *.map *.log
    if ($LASTEXITCODE -ge 8) { throw "robocopy web/$name failed: $LASTEXITCODE" }
}

if (-not (Test-Path (Join-Path $CashierPublish "CashRegister.exe"))) { throw "Missing CashRegister.exe in $CashierPublish" }
Copy-Item $CashierPublish (Join-Path $Cashier "win10") -Recurse -Force
Remove-AnyPath (Join-Path $Cashier "win10\server.json")
Set-Content (Join-Path $Cashier "win10\server.json") '{"url":"http://127.0.0.1:8081/"}' -Encoding utf8

Copy-Item (Join-Path $RepoRoot "deploy/MicrosoftEdgeWebView2RuntimeInstallerX64.exe") (Join-Path $Cashier "webview2") -Force
Copy-Item (Join-Path $RepoRoot "offline/install-resources/db/schema.sql") (Join-Path $Server "migrations") -Force
# 迁移清单与 migrations-manifest.json 必须一一对应；用通配避免新增迁移漏拷。
Copy-Item (Join-Path $RepoRoot "offline/install-resources/db/migrations/*.sql") (Join-Path $Server "migrations") -Force
Copy-Item (Join-Path $RepoRoot "offline/migrations-manifest.json") (Join-Path $Server "migrations/migrations.json") -Force

# Nginx config template and listen-switch tooling are staged next to the nginx
# distribution; setup.iss copies server/* recursively and install-services.ps1
# runs configure-nginx.ps1 before registering the services.
$serverScripts = Join-Path $Server "scripts"
if (Test-Path -LiteralPath $serverScripts) { Remove-Item -LiteralPath $serverScripts -Recurse -Force }
New-Item -ItemType Directory -Force -Path $serverScripts | Out-Null
Copy-Item (Join-Path $RepoRoot "offline/config/nginx/nginx.conf.template") (Join-Path $Server "nginx/conf/nginx.conf.template") -Force
# Generated listen/config files contain test or previous-machine paths; the
# installer renders nginx.conf from the template before services start.
Get-ChildItem -LiteralPath (Join-Path $Server "nginx/conf") -File -Force |
    Where-Object { $_.Name -match '^(nginx\.conf|listen-.*\.conf|listen\.active\.(bak|conf|tmp-.*|replaced-.*))$' } |
    Remove-Item -Force -ErrorAction SilentlyContinue
# Nginx test runs may leave pid/log/temp files in the staged distribution;
# the installed service writes to ProgramData instead.
foreach ($generatedDir in @("logs", "temp")) {
    $dir = Join-Path $Server "nginx/$generatedDir"
    if (Test-Path -LiteralPath $dir) {
        Get-ChildItem -LiteralPath $dir -Force -ErrorAction SilentlyContinue |
            Remove-Item -Recurse -Force -ErrorAction SilentlyContinue
    }
}
Copy-Item (Join-Path $RepoRoot "offline/scripts/configure-nginx.ps1") (Join-Path $Server "scripts/configure-nginx.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/configure-firewall.ps1") (Join-Path $Server "scripts/configure-firewall.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/lan-policy.ps1") (Join-Path $Server "scripts/lan-policy.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/switch-nginx-listen.ps1") (Join-Path $Server "scripts/switch-nginx-listen.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/sync-lan-url.ps1") (Join-Path $Server "scripts/sync-lan-url.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/update-lan-url.ps1") (Join-Path $Server "scripts/update-lan-url.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/update-lan-url.php") (Join-Path $Server "scripts/update-lan-url.php") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/backup-instance.ps1") (Join-Path $Server "scripts/backup-instance.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/backup-instance.php") (Join-Path $Server "scripts/backup-instance.php") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/backup-retention.php") (Join-Path $Server "scripts/backup-retention.php") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/backup-scheduled.ps1") (Join-Path $Server "scripts/backup-scheduled.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/backup-schedule.ps1") (Join-Path $Server "scripts/backup-schedule.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/backup-now.ps1") (Join-Path $Server "scripts/backup-now.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/restore-instance.php") (Join-Path $Server "scripts/restore-instance.php") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/restore-with-services.ps1") (Join-Path $Server "scripts/restore-with-services.ps1") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/diagnose-instance.php") (Join-Path $Server "scripts/diagnose-instance.php") -Force
Copy-Item (Join-Path $RepoRoot "offline/scripts/diagnose-instance.ps1") (Join-Path $Server "scripts/diagnose-instance.ps1") -Force
New-Item -ItemType Directory -Force -Path (Join-Path $Server "backup") | Out-Null
Copy-Item (Join-Path $RepoRoot "offline/backup/exclusions.json") (Join-Path $Server "backup/exclusions.json") -Force

$required = @(
    "server/backend/yii", "server/php/php.exe", "server/mysql/bin/mysqld.exe",
    "server/nginx/nginx.exe", "server/nginx/conf/nginx.conf.template",
    "server/scripts/configure-nginx.ps1", "server/scripts/configure-firewall.ps1", "server/scripts/lan-policy.ps1",
    "server/scripts/switch-nginx-listen.ps1", "server/scripts/sync-lan-url.ps1",
    "server/scripts/update-lan-url.ps1", "server/scripts/update-lan-url.php",
    "server/scripts/backup-instance.ps1", "server/scripts/backup-instance.php",
    "server/scripts/backup-retention.php", "server/scripts/backup-scheduled.ps1",
    "server/scripts/backup-schedule.ps1", "server/scripts/backup-now.ps1",
    "server/scripts/restore-instance.php", "server/scripts/restore-with-services.ps1",
    "server/scripts/diagnose-instance.php", "server/scripts/diagnose-instance.ps1",
    "server/backup/exclusions.json",
    "server/migrations/migrations.json",
    "server/shared/license/license-features-v1.json", "server/shared/license/route-catalog-v1.json",
    "server/shared/i18n/locales.json",
    "web/boss/index.html", "web/kds/index.html", "web/h5/index.html", "web/waiter/index.html",
    "cashier/win10/CashRegister.exe", "cashier/webview2/MicrosoftEdgeWebView2RuntimeInstallerX64.exe"
)
foreach ($rel in $required) {
    if (-not (Test-Path (Join-Path $Stage $rel))) { throw "Staging missing: $rel" }
}

# Debug symbols and import libraries are build-only artifacts. Remove them from
# the distributable staging tree so MySQL's 500+ MB of .pdb/.lib files do not
# inflate the installer and download.
$stageRootResolved = (Resolve-Path -LiteralPath $Stage).Path
$debugArtifacts = Get-ChildItem -LiteralPath $Stage -Recurse -File -Force |
    Where-Object { $_.Extension -in '.pdb', '.lib' }
foreach ($artifact in $debugArtifacts) {
    if (-not $artifact.FullName.StartsWith(
        $stageRootResolved + [IO.Path]::DirectorySeparatorChar,
        [StringComparison]::OrdinalIgnoreCase)) {
        throw "Refusing to remove debug artifact outside staging: $($artifact.FullName)"
    }
    Remove-Item -LiteralPath $artifact.FullName -Force
}

$forbiddenNames = @(
    "db.local.php", "db_export.php", "oplog_maintenance.php", "_q.php",
    "offline.env", "mysql-root.txt", "admin-initial-password.txt", ".env", ".env.local"
)
$forbiddenExt = @(".key", ".pem", ".p12", ".pfx", ".log")
$bad = @()
$reparse = @()
Get-ChildItem -Path $Stage -Recurse -Force | ForEach-Object {
    if (($_.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) { $reparse += $_.FullName; return }
    if (-not $_.PSIsContainer) {
        $name = $_.Name.ToLowerInvariant()
        $isEnvFile = $name.StartsWith(".env")
        $isForbidden = ($forbiddenNames -contains $name) -or $isEnvFile -or
            ($forbiddenExt -contains $_.Extension.ToLowerInvariant())
        if ($isForbidden) { $bad += $_.FullName }
    }
}
if ($bad.Count -gt 0) { throw "Forbidden secret files in staging: $($bad -join ', ')" }
if ($reparse.Count -gt 0) { throw "Reparse points in staging: $($reparse -join ', ')" }

$dbPhp = Join-Path $Server "backend/config/db.php"
$dbTemplate = Join-Path $backendSrc "config/db.example.php"
if (-not (Test-Path $dbPhp)) { throw "sanitized config/db.php missing" }
$dbPhpSha = (Get-FileHash -Algorithm SHA256 $dbPhp).Hash.ToLowerInvariant()
$dbTemplateSha = (Get-FileHash -Algorithm SHA256 $dbTemplate).Hash.ToLowerInvariant()
if ($dbPhpSha -ne $dbTemplateSha) { throw "staged config/db.php is not the sanitized template" }

# Only scan application text files; vendor bundles can contain documentation
# examples with placeholder passwords. Any hit in first-party code is a blocker.
$secretPatterns = @(
    'wsluser',
    'DB_PASS\s*=\s*[''"]?[A-Za-z0-9+/=_-]{6,}',
    '[''"]password[''"]\s*=>\s*[''"][^''"]{8,}[''"]',
    'mysql:host=[^''"\s]+;[^''"\s]*password='
)
$contentHits = @()
Get-ChildItem -Path $Stage -Recurse -File -Force |
    Where-Object { $_.FullName -notmatch '\\vendor\\' -and $_.Length -lt 5MB } |
    ForEach-Object {
        $file = $_
        try {
            $hits = Select-String -LiteralPath $file.FullName -Pattern $secretPatterns -AllMatches -ErrorAction Stop
        } catch {
            $hits = @()
        }
        foreach ($m in $hits) {
            $contentHits += [pscustomobject]@{
                path = $file.FullName
                line = $m.LineNumber
                pattern = $m.Pattern
            }
        }
    }
if ($contentHits.Count -gt 0) {
    $first = $contentHits[0]
    throw "Potential plaintext secret in staging: $($first.path):$($first.line) [$($first.pattern)]"
}

$manifest = [ordered]@{
    generatedAt = (Get-Date).ToString("o")
    stage = $Stage
    cashierSource = $CashierPublish
    forbiddenFiles = $bad
    reparsePoints = $reparse
    secretContentHits = $contentHits
    dbPhpSha256 = $dbPhpSha
    dbTemplateSha256 = $dbTemplateSha
    fileCount = (Get-ChildItem $Stage -Recurse -File -Force | Measure-Object).Count
}
[System.IO.File]::WriteAllText((Join-Path $Stage "staging-manifest.json"),
    ($manifest | ConvertTo-Json -Depth 5), (New-Object System.Text.UTF8Encoding($false)))
Write-Host "OFF-03_APP_STAGING_PASS $Stage"
