<#
.SYNOPSIS
OFF-04 offline fail-closed attacks:
  * WinSW hard-injects DEPLOYMENT_MODE=offline / LICENSE_ENFORCEMENT=1;
  * missing / partial offline.env makes requests fail (HTTP 500);
  * cloud/offline or enforcement conflicts fail;
  * sanitized config/db.php and LishoufuSvc refuse offline startup without config.

Uses a temp ProgramData-like directory and a dummy DB name; ping is exempt and
does not query MySQL, so the control case only needs a well-formed environment.
#>
param(
    [int]$Port = 8095,
    [string]$OutDir = "",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$MysqlExe = "",
    [string]$Fixture = ""
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-04-2026-10-31/failclosed" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $RepoRoot "offline/staging/server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $RepoRoot "offline/staging/server/php/php.ini" }
if ($MysqlExe -eq "") { $MysqlExe = Join-Path $RepoRoot "offline/staging/server/mysql/bin/mysql.exe" }
if ($Fixture -eq "") { $Fixture = Join-Path $RepoRoot "tools/offline-license-fixture.php" }
$Backend = Join-Path $RepoRoot "backend-interface-yii2.0.55"
$ProgramData = Join-Path $OutDir "programdata"
$ConfigDir = Join-Path $ProgramData "config"
$DataDir = Join-Path $ProgramData "data"
$LicenseDir = Join-Path $ProgramData "license"
$ValidEnv = Join-Path $ConfigDir "offline.valid.env"
$PartialEnv = Join-Path $ConfigDir "offline.partial.env"
$ModeConflictEnv = Join-Path $ConfigDir "offline.mode-conflict.env"
$EnfConflictEnv = Join-Path $ConfigDir "offline.enforcement-conflict.env"
$QrMissingEnv = Join-Path $ConfigDir "offline.qr-missing.env"
$QrInvalidEnv = Join-Path $ConfigDir "offline.qr-invalid.env"
$MissingEnv = Join-Path $ConfigDir "offline.does-not-exist.env"
$KeysDir = Join-Path $OutDir "keys"
$InitialPasswordFile = Join-Path $ConfigDir "admin-initial-password.txt"
$DbName = "cashreg_off04_failclosed"
$DummyDsn = "mysql:host=127.0.0.1;port=3306;dbname=$DbName;charset=utf8mb4"
$MysqlCnf = Join-Path $OutDir "mysql-client.cnf"

$failures = New-Object System.Collections.Generic.List[string]
$results = New-Object System.Collections.Generic.List[object]

function Assert-True([string]$Name, [bool]$Condition, [string]$Detail = "") {
    $results.Add([pscustomobject]@{ name = $Name; pass = $Condition; detail = $Detail })
    if (-not $Condition) { $script:failures.Add("$Name $Detail") }
}
function Write-Utf8([string]$Path, [string]$Text) {
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}
function Hash-Text([string]$Value) {
    $sha = [System.Security.Cryptography.SHA256]::Create()
    return -join ($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($Value)) | ForEach-Object { $_.ToString("x2") })
}
Add-Type -AssemblyName System.Net.Http | Out-Null
function Get-Status([string]$Route = "tblgoods/ping") {
    $client = [System.Net.Http.HttpClient]::new()
    try {
        $r = $client.GetAsync("http://127.0.0.1:$Port/index.php?r=$Route").GetAwaiter().GetResult()
        return [int]$r.StatusCode
    } catch {
        return 0
    } finally {
        $client.Dispose()
    }
}
function Stop-TestServer($Process) {
    if ($Process -and -not $Process.HasExited) { Stop-Process -Id $Process.Id -Force -ErrorAction SilentlyContinue }
    try {
        Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue |
            ForEach-Object { Stop-Process -Id $_.OwningProcess -Force -ErrorAction SilentlyContinue }
    } catch { }
}
function Start-TestServer([string]$EnvFile) {
    $env:LSF_OFFLINE_ENV = $EnvFile
    $env:DEPLOYMENT_MODE = "offline"
    $env:LICENSE_ENFORCEMENT = "1"
    $env:DB_DSN = $DummyDsn
    $env:DB_USER = "wsluser"
    $env:DB_PASS = "wsluser"
    $tag = [IO.Path]::GetFileNameWithoutExtension($EnvFile)
    $out = Join-Path $OutDir "server-$tag.out.log"
    $err = Join-Path $OutDir "server-$tag.err.log"
    $p = Start-Process -FilePath $PhpExe -ArgumentList @("-c", $PhpIni, "-S", "127.0.0.1:$Port", "-t", "web") `
        -WorkingDirectory $Backend -PassThru -WindowStyle Hidden `
        -RedirectStandardOutput $out -RedirectStandardError $err
    for ($i = 0; $i -lt 40; $i++) {
        Start-Sleep -Milliseconds 250
        if ((Get-Status) -ne 0) { return $p }
        if ($p.HasExited) { break }
    }
    return $p
}

# --- prepare a well-formed offline environment ------------------------------
foreach ($required in @($PhpExe, $PhpIni, $MysqlExe, $Fixture)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
if (Test-Path -LiteralPath $OutDir) { Remove-Item -LiteralPath $OutDir -Recurse -Force }
New-Item -ItemType Directory -Force -Path $OutDir, $ConfigDir, $DataDir, $LicenseDir, $KeysDir | Out-Null
Write-Utf8 $MysqlCnf "[client]`nuser=wsluser`npassword=wsluser`nhost=127.0.0.1`nport=3306`n"
& $MysqlExe "--defaults-extra-file=$MysqlCnf" -e "CREATE DATABASE IF NOT EXISTS $DbName CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
if ($LASTEXITCODE -ne 0) { throw "cannot create fail-closed test database $DbName" }
$installationId = "LSF-FAILCLOSED-" + ([guid]::NewGuid().ToString("N").Substring(0, 8).ToUpperInvariant())
$components = [ordered]@{
    machineGuid = Hash-Text "FAILCLOSED-MACHINE"
    systemVolume = Hash-Text "FAILCLOSED-VOLUME"
    baseboardUuid = Hash-Text "FAILCLOSED-BOARD"
}
$componentsFile = Join-Path $OutDir "components.json"
Write-Utf8 $componentsFile (($components | ConvertTo-Json -Compress) + "`n")
& $PhpExe -c $PhpIni $Fixture keygen "--out-dir=$KeysDir" | Out-Null
if ($LASTEXITCODE -ne 0) { throw "keygen failed" }
& $PhpExe -c $PhpIni $Fixture clockkey "--path=$(Join-Path $LicenseDir 'clock.key')" | Out-Null
if ($LASTEXITCODE -ne 0) { throw "clockkey failed" }
& $PhpExe -c $PhpIni $Fixture clockstate "--path=$(Join-Path $LicenseDir 'clock.state')" `
    "--key-path=$(Join-Path $LicenseDir 'clock.key')" "--installation-id=$installationId" | Out-Null
if ($LASTEXITCODE -ne 0) { throw "clockstate failed" }
Write-Utf8 $InitialPasswordFile "InitPass123!`n"

& $PhpExe -c $PhpIni $Fixture env "--out=$ValidEnv" "--installation-id=$installationId" `
    "--components-file=$componentsFile" "--keys-file=$(Join-Path $KeysDir 'public-keys.json')" `
    "--key-file=$(Join-Path $LicenseDir 'clock.key')" "--state-file=$(Join-Path $LicenseDir 'clock.state')" `
    "--data-dir=$DataDir" "--license-dir=$LicenseDir" "--db-dsn=$DummyDsn" "--db-user=wsluser" "--db-pass=wsluser" `
    "--initial-password-file=$InitialPasswordFile" | Out-Null
if ($LASTEXITCODE -ne 0) { throw "valid offline.env generation failed" }

$validText = [IO.File]::ReadAllText($ValidEnv, [Text.Encoding]::UTF8)
Write-Utf8 $PartialEnv ("DEPLOYMENT_MODE=`"offline`"`nLICENSE_ENFORCEMENT=`"1`"`nLSF_DATA_DIR=`"$($DataDir -replace '\\','/')`"`n")
Write-Utf8 $ModeConflictEnv ($validText.Replace('DEPLOYMENT_MODE="offline"', 'DEPLOYMENT_MODE="cloud"').Replace('LICENSE_ENFORCEMENT="1"', 'LICENSE_ENFORCEMENT="0"'))
Write-Utf8 $EnfConflictEnv ($validText.Replace('LICENSE_ENFORCEMENT="1"', 'LICENSE_ENFORCEMENT="0"'))
$qrMissingText = ($validText -split "`n" | Where-Object {
    $_ -notmatch '^LICENSE_QR_KEYS_JSON=' -and $_ -notmatch '^LICENSE_QR_CURRENT_KEY='
}) -join "`n"
Write-Utf8 $QrMissingEnv $qrMissingText
$invalidQrLine = 'LICENSE_QR_KEYS_JSON="{\"qr-v1\":\"AAAAAAAAAAAAAAAAAAAAAA==\"}"'
$qrInvalidText = [regex]::Replace($validText, '(?m)^LICENSE_QR_KEYS_JSON=.*$', $invalidQrLine)
Write-Utf8 $QrInvalidEnv $qrInvalidText
Remove-Item -LiteralPath $MissingEnv -ErrorAction SilentlyContinue

$server = $null
try {
    # 1. Valid control.
    $server = Start-TestServer $ValidEnv
    Assert-True "valid-offline-ping" ((Get-Status "tblgoods/ping") -eq 200) "expected 200"
    Stop-TestServer $server; $server = $null

    # 2. Missing offline.env => request failure.
    $server = Start-TestServer $MissingEnv
    Assert-True "missing-env-file-ping" ((Get-Status "tblgoods/ping") -eq 500) "expected 500"
    Stop-TestServer $server; $server = $null

    # 3. Partial offline.env => request failure.
    $server = Start-TestServer $PartialEnv
    Assert-True "partial-env-file-ping" ((Get-Status "tblgoods/ping") -eq 500) "expected 500"
    Stop-TestServer $server; $server = $null

    # 4. cloud/offline conflict => request failure.
    $server = Start-TestServer $ModeConflictEnv
    Assert-True "mode-conflict-ping" ((Get-Status "tblgoods/ping") -eq 500) "expected 500"
    Stop-TestServer $server; $server = $null

    # 5. enforcement conflict => request failure.
    $server = Start-TestServer $EnfConflictEnv
    Assert-True "enforcement-conflict-ping" ((Get-Status "tblgoods/ping") -eq 500) "expected 500"
    Stop-TestServer $server; $server = $null

    # 6. Missing QR keyring => request failure.
    $server = Start-TestServer $QrMissingEnv
    Assert-True "qr-missing-ping" ((Get-Status "tblgoods/ping") -eq 500) "expected 500"
    Stop-TestServer $server; $server = $null

    # 7. Invalid (16-byte) QR key => request failure.
    $server = Start-TestServer $QrInvalidEnv
    Assert-True "qr-invalid-ping" ((Get-Status "tblgoods/ping") -eq 500) "expected 500"
    Stop-TestServer $server; $server = $null
} finally {
    Stop-TestServer $server
}

# --- sanitized db.php fail-closed (staged template source) ------------------
function Test-DbConfig([string]$EnvFile, [string]$Label) {
    $env:LSF_OFFLINE_ENV = $EnvFile
    $env:DEPLOYMENT_MODE = "offline"
    $env:LICENSE_ENFORCEMENT = "1"
    Remove-Item Env:DB_DSN -ErrorAction SilentlyContinue
    Remove-Item Env:DB_USER -ErrorAction SilentlyContinue
    Remove-Item Env:DB_PASS -ErrorAction SilentlyContinue
    $code = "require '" + (Join-Path $Backend "config/db.example.php").Replace("'", "''") + "'; echo 'DB_CONFIG_OK';"
    $oldEap = $ErrorActionPreference
    $ErrorActionPreference = "Continue"
    try {
        $out = & $PhpExe -c $PhpIni -r $code 2>&1 | Out-String
        $exitCode = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $oldEap
    }
    return [pscustomobject]@{ ExitCode = $exitCode; Output = $out.Trim() }
}
$r = Test-DbConfig $MissingEnv "missing"
Assert-True "db-config-missing-env" ($r.ExitCode -ne 0) ("exit=$($r.ExitCode) out=$($r.Output)")
$r = Test-DbConfig $PartialEnv "partial"
Assert-True "db-config-partial-env" ($r.ExitCode -ne 0) ("exit=$($r.ExitCode) out=$($r.Output)")
$r = Test-DbConfig $ValidEnv "valid"
Assert-True "db-config-valid-env" ($r.ExitCode -eq 0 -and $r.Output -match "DB_CONFIG_OK") ("exit=$($r.ExitCode) out=$($r.Output)")

# --- check_license_runtime rejects cloud/offline confusion ------------------
$runtimeScript = Join-Path $Backend "scripts/check_license_runtime.php"
function Test-LicenseRuntime([string]$EnvFile, [string]$Mode, [string]$Enf) {
    $env:LSF_OFFLINE_ENV = $EnvFile
    $env:DEPLOYMENT_MODE = $Mode
    $env:LICENSE_ENFORCEMENT = $Enf
    $oldEap = $ErrorActionPreference
    $ErrorActionPreference = "Continue"
    try {
        $out = & $PhpExe -c $PhpIni $runtimeScript --json 2>&1 | Out-String
        $exitCode = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $oldEap
    }
    $parsed = $null
    try { $parsed = $out | ConvertFrom-Json } catch { }
    return [pscustomobject]@{ ExitCode = $exitCode; Json = $parsed; Output = $out.Trim() }
}
$r = Test-LicenseRuntime $ValidEnv "offline" "1"
Assert-True "runtime-valid-config" ($r.ExitCode -eq 0 -and $r.Json.ok -eq $true) ("exit=$($r.ExitCode) out=$($r.Output)")
$r = Test-LicenseRuntime $MissingEnv "offline" "1"
Assert-True "runtime-missing-env" ($r.ExitCode -eq 1 -and @($r.Json.errors) -contains "offline_env_missing") ("exit=$($r.ExitCode) errors=$(@($r.Json.errors) -join ',')")
$r = Test-LicenseRuntime $ModeConflictEnv "offline" "1"
Assert-True "runtime-mode-conflict" ($r.ExitCode -eq 1 -and @($r.Json.errors) -contains "deployment_mode_conflict") ("exit=$($r.ExitCode) errors=$(@($r.Json.errors) -join ',')")
$r = Test-LicenseRuntime $EnfConflictEnv "offline" "1"
Assert-True "runtime-enforcement-conflict" ($r.ExitCode -eq 1 -and @($r.Json.errors) -contains "enforcement_conflict") ("exit=$($r.ExitCode) errors=$(@($r.Json.errors) -join ',')")
$r = Test-LicenseRuntime $QrMissingEnv "offline" "1"
Assert-True "runtime-qr-missing" ($r.ExitCode -eq 1 -and @($r.Json.errors) -contains "qr_keyring_incomplete") ("exit=$($r.ExitCode) errors=$(@($r.Json.errors) -join ',')")
$r = Test-LicenseRuntime $QrInvalidEnv "offline" "1"
Assert-True "runtime-qr-invalid" ($r.ExitCode -eq 1 -and (@($r.Json.errors) -contains "qr_key_invalid:qr-v1")) ("exit=$($r.ExitCode) errors=$(@($r.Json.errors) -join ',')")

# --- config-service refuses offline startup without configuration -----------
$env:DEPLOYMENT_MODE = "offline"
$env:LSF_OFFLINE_ENV = $MissingEnv
$env:LSF_CONFIG_PATH = (Join-Path $ConfigDir "server.json")
$env:LSF_CONFIG_PORT = [string]($Port + 1)
$serviceOut = Join-Path $OutDir "config-service.out.log"
$serviceErr = Join-Path $OutDir "config-service.err.log"
$oldEap = $ErrorActionPreference
$ErrorActionPreference = "Continue"
try {
    & $PhpExe -c $PhpIni (Join-Path $RepoRoot "offline/services/config-service.php") 1>$serviceOut 2>$serviceErr | Out-Null
    $svcExit = $LASTEXITCODE
} finally {
    $ErrorActionPreference = $oldEap
}
Assert-True "config-service-missing-env-exit2" ($svcExit -eq 2) ("exit=$svcExit")

# --- WinSW hard identifiers -------------------------------------------------
foreach ($xmlName in @("LishoufuPHP.xml", "LishoufuPrintWorker.xml", "LishoufuSvc.xml")) {
    [xml]$xml = Get-Content -LiteralPath (Join-Path $RepoRoot "offline/services/$xmlName")
    $mode = @($xml.service.env | Where-Object { $_.name -eq "DEPLOYMENT_MODE" -and $_.value -eq "offline" })
    $enf = @($xml.service.env | Where-Object { $_.name -eq "LICENSE_ENFORCEMENT" -and $_.value -eq "1" })
    Assert-True "winsw-$xmlName" ($mode.Count -eq 1 -and $enf.Count -eq 1) "mode=$($mode.Count) enforcement=$($enf.Count)"
}

# Restore process env for any later commands.
Remove-Item Env:LSF_OFFLINE_ENV -ErrorAction SilentlyContinue
Remove-Item Env:DEPLOYMENT_MODE -ErrorAction SilentlyContinue
Remove-Item Env:LICENSE_ENFORCEMENT -ErrorAction SilentlyContinue
Remove-Item Env:DB_DSN -ErrorAction SilentlyContinue
Remove-Item Env:DB_USER -ErrorAction SilentlyContinue
Remove-Item Env:DB_PASS -ErrorAction SilentlyContinue

$resultsJson = [string](ConvertTo-Json -InputObject ([object[]]$results.ToArray()) -Depth 8)
Write-Utf8 (Join-Path $OutDir "failclosed-results.json") $resultsJson
[IO.File]::WriteAllText((Join-Path $OutDir "failclosed.json"),
    ([string](ConvertTo-Json -InputObject ([pscustomobject]@{
        generatedAt = (Get-Date).ToString("o")
        failures = [string[]]$failures.ToArray()
        results = [object[]]$results.ToArray()
    }) -Depth 8)), (New-Object Text.UTF8Encoding($false)))

if ($failures.Count -gt 0) {
    $failures | Set-Content (Join-Path $OutDir "failures.txt") -Encoding utf8
    Write-Error ("OFF-04 FAIL-CLOSED FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-04_FAILCLOSED_PASS $OutDir"
