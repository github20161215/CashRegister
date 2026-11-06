param(
    [switch]$SkipDownload,
    [string]$StageRoot = ""
)

$ErrorActionPreference = "Stop"
$OfflineRoot = Split-Path -Parent $PSScriptRoot
$RepoRoot = Split-Path -Parent $OfflineRoot
if ($StageRoot -eq "") { $StageRoot = Join-Path $OfflineRoot "staging" }
$CacheRoot = Join-Path $OfflineRoot "cache"
$EvidenceRoot = Join-Path $RepoRoot "work/offline-off-01-2026-10-31"
New-Item -ItemType Directory -Force -Path $CacheRoot, $StageRoot, $EvidenceRoot | Out-Null

$manifest = Get-Content (Join-Path $OfflineRoot "runtime-manifest.json") -Raw | ConvertFrom-Json

function Get-Artifact($name, $entry) {
    $path = Join-Path $CacheRoot $entry.file
    if (-not (Test-Path $path)) {
        if ($SkipDownload) { throw "Missing cached artifact: $($entry.file)" }
        Write-Host "Downloading $name $($entry.version)"
        Invoke-WebRequest -Uri $entry.url -OutFile $path -UseBasicParsing
    }
    $hash = (Get-FileHash -Algorithm SHA256 -Path $path).Hash.ToLowerInvariant()
    if ($entry.sha256 -eq "PENDING") {
        Write-Warning "$name SHA256 is PENDING; computed=$hash"
    } elseif ($hash -ne $entry.sha256.ToLowerInvariant()) {
        throw "$name SHA256 mismatch: expected=$($entry.sha256) actual=$hash"
    }
    return $path
}

function Expand-Into($zip, $target, $nestedName = "") {
    $tmp = Join-Path $env:TEMP ("lishoufu-stage-" + [guid]::NewGuid().ToString("N"))
    New-Item -ItemType Directory -Force -Path $tmp | Out-Null
    Expand-Archive -Path $zip -DestinationPath $tmp -Force
    New-Item -ItemType Directory -Force -Path $target | Out-Null
    if ($nestedName -ne "") {
        $src = Join-Path $tmp $nestedName
        if (-not (Test-Path $src)) { throw "Expected nested directory $nestedName in $zip" }
        Copy-Item -Path (Join-Path $src "*") -Destination $target -Recurse -Force
    } else {
        Copy-Item -Path (Join-Path $tmp "*") -Destination $target -Recurse -Force
    }
    Remove-Item -Recurse -Force $tmp
}

$phpZip = Get-Artifact "php" $manifest.runtime.php
$mysqlZip = Get-Artifact "mysql" $manifest.runtime.mysql
$nginxZip = Get-Artifact "nginx" $manifest.runtime.nginx
$winSw = Get-Artifact "winsw" $manifest.runtime.winsw

Expand-Into $phpZip (Join-Path $StageRoot "server/php")
Expand-Into $mysqlZip (Join-Path $StageRoot "server/mysql") $manifest.runtime.mysql.nested
Expand-Into $nginxZip (Join-Path $StageRoot "server/nginx") $manifest.runtime.nginx.nested
Copy-Item (Join-Path $OfflineRoot "config/php/php.ini") (Join-Path $StageRoot "server/php/php.ini") -Force
New-Item -ItemType Directory -Force -Path (Join-Path $StageRoot "server/services") | Out-Null
Copy-Item $winSw (Join-Path $StageRoot "server/services/WinSW.NET461.exe") -Force

$webviewSource = Join-Path $RepoRoot $manifest.runtime.webview2.source
$webviewTargetDir = Join-Path $StageRoot "cashier/webview2"
New-Item -ItemType Directory -Force -Path $webviewTargetDir | Out-Null
if (-not (Test-Path $webviewSource)) { throw "WebView2 installer missing: $webviewSource" }
$wvHash = (Get-FileHash -Algorithm SHA256 -Path $webviewSource).Hash.ToLowerInvariant()
if ($wvHash -ne $manifest.runtime.webview2.sha256.ToLowerInvariant()) {
    throw "WebView2 SHA256 mismatch: expected=$($manifest.runtime.webview2.sha256) actual=$wvHash"
}
Copy-Item $webviewSource (Join-Path $webviewTargetDir $manifest.runtime.webview2.file) -Force

$phpExe = Join-Path $StageRoot "server/php/php.exe"
$phpVersion = & $phpExe -c (Join-Path $StageRoot "server/php/php.ini") -v | Select-Object -First 1
$checker = Join-Path $RepoRoot "backend-interface-yii2.0.55/scripts/check_runtime_extensions.php"
Push-Location (Join-Path $StageRoot "server/php")
try {
    $extensionJson = & $phpExe -c php.ini $checker --profile=windows --json | Out-String
    $extensionJson | Set-Content (Join-Path $EvidenceRoot "php-extensions.json") -Encoding utf8
    if ($LASTEXITCODE -ne 0) { throw "PHP extension gate failed; see php-extensions.json" }
} finally {
    Pop-Location
}

$mysqlExe = Join-Path $StageRoot "server/mysql/bin/mysqld.exe"
$nginxExe = Join-Path $StageRoot "server/nginx/nginx.exe"
$oldEap = $ErrorActionPreference
$ErrorActionPreference = "Continue"
$mysqlVersion = (& $mysqlExe --version 2>&1 | Out-String).Trim()
$nginxRaw = (& $nginxExe -v 2>&1 | Out-String)
$nginxVersion = (($nginxRaw -split "`r?`n") | Where-Object { $_ -match "nginx version:" } | Select-Object -First 1).Trim()
if ($nginxVersion -match "nginx version:\s*(nginx/\S+)") { $nginxVersion = $Matches[1] }
$ErrorActionPreference = $oldEap
if ($nginxVersion -eq "") { throw "Unable to read nginx version from: $nginxRaw" }
$wvSignature = Get-AuthenticodeSignature (Join-Path $webviewTargetDir $manifest.runtime.webview2.file)
$wvSigner = if ($wvSignature.SignerCertificate) { $wvSignature.SignerCertificate.Subject } else { "" }

$report = [ordered]@{
    generatedAt = (Get-Date).ToString("o")
    stageRoot = $StageRoot
    php = [ordered]@{ version = $phpVersion; sha256 = (Get-FileHash -Algorithm SHA256 $phpZip).Hash.ToLowerInvariant() }
    mysql = [ordered]@{ version = $mysqlVersion; sha256 = (Get-FileHash -Algorithm SHA256 $mysqlZip).Hash.ToLowerInvariant() }
    nginx = [ordered]@{ version = $nginxVersion; sha256 = (Get-FileHash -Algorithm SHA256 $nginxZip).Hash.ToLowerInvariant() }
    webview2 = [ordered]@{ version = $manifest.runtime.webview2.version; sha256 = $wvHash
        authenticodeStatus = [string]$wvSignature.Status; signer = $wvSigner }
    winsw = [ordered]@{ version = $manifest.runtime.winsw.version; sha256 = (Get-FileHash -Algorithm SHA256 $winSw).Hash.ToLowerInvariant() }
    phpExtensions = ($extensionJson | ConvertFrom-Json)
}
$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
[System.IO.File]::WriteAllText((Join-Path $EvidenceRoot "stage-report.json"),
    ($report | ConvertTo-Json -Depth 8), $utf8NoBom)
[System.IO.File]::WriteAllText((Join-Path $EvidenceRoot "php-extensions.json"),
    $extensionJson, $utf8NoBom)
Write-Host "OFF-01_STAGE_PASS"
