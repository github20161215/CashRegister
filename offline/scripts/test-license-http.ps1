<#
.SYNOPSIS
OFF-04 A5/A15 HTTP matrix: LICENSE_ENFORCEMENT=1, installation id/fingerprint/
request-code, trial/base/entitlement import, real HTTP 403 matrix, exportReadOnly,
first-login password change then license-import, clock anomaly + clock-sync.
Also carries OFF-05 table-QR / H5-session / LAN-IP-change assertions.

Uses a dedicated MySQL database and a temp ProgramData-like directory. It never
touches C:\Lishoufu or C:\ProgramData\Lishoufu.
#>
param(
    [int]$Port = 8094,
    [string]$OutDir = "",
    [string]$DbName = "cashreg_off04_http",
    [string]$ShopCode = "SH-OFF04",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$MysqlExe = "",
    [string]$Fixture = "",
    [switch]$UseStagedBackend
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-04-2026-10-31/http-matrix" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $RepoRoot "offline/staging/server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $RepoRoot "offline/staging/server/php/php.ini" }
if ($MysqlExe -eq "") { $MysqlExe = Join-Path $RepoRoot "offline/staging/server/mysql/bin/mysql.exe" }
if ($Fixture -eq "") { $Fixture = Join-Path $RepoRoot "tools/offline-license-fixture.php" }

$Backend = if ($UseStagedBackend) {
    Join-Path $RepoRoot "offline/staging/server/backend"
} else {
    Join-Path $RepoRoot "backend-interface-yii2.0.55"
}
$Dsn = "mysql:host=127.0.0.1;port=3306;dbname=$DbName;charset=utf8mb4"
$DbUser = "wsluser"
$DbPass = "wsluser"
$ProgramData = Join-Path $OutDir "programdata"
$ConfigDir = Join-Path $ProgramData "config"
$DataDir = Join-Path $ProgramData "data"
$LicenseDir = Join-Path $ProgramData "license"
$EnvFile = Join-Path $ConfigDir "offline.env"
$InitialPasswordFile = Join-Path $ConfigDir "admin-initial-password.txt"
$KeysDir = Join-Path $OutDir "keys"
$ResponsesDir = Join-Path $OutDir "responses"
$MachineCode = "OFF04-MACHINE"
$InstallationId = "LSF-OFF04TEST-" + ([guid]::NewGuid().ToString("N").Substring(0, 8).ToUpperInvariant())

$failures = New-Object System.Collections.Generic.List[string]
$results = New-Object System.Collections.Generic.List[object]
$server = $null

function Assert-True([string]$Name, [bool]$Condition, [string]$Detail = "") {
    $results.Add([pscustomobject]@{ name = $Name; pass = $Condition; detail = $Detail })
    if (-not $Condition) { $script:failures.Add("$Name $Detail") }
}

function Utf8NoBom([string]$Text) {
    return (New-Object System.Text.UTF8Encoding($false)).GetBytes($Text)
}

function Write-Utf8([string]$Path, [string]$Text) {
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}

function Read-Json([string]$Path) {
    return [IO.File]::ReadAllText($Path, [Text.Encoding]::UTF8) | ConvertFrom-Json
}

function Grant-ServerJsonWrite([string]$Path) {
    $meSid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    & "$env:SystemRoot\System32\icacls.exe" $Path /grant "*${meSid}:F" /Q 2>$null | Out-Null
}

function Copy-Map($Map) {
    $copy = [ordered]@{}
    foreach ($key in $Map.Keys) { $copy[$key] = $Map[$key] }
    return $copy
}

function Write-OfflineEnv([string]$Path, [string]$ComponentsPath) {
    & $PhpExe -c $PhpIni $Fixture env "--out=$Path" "--installation-id=$InstallationId" `
        "--components-file=$ComponentsPath" "--keys-file=$(Join-Path $KeysDir 'public-keys.json')" `
        "--key-file=$(Join-Path $LicenseDir 'clock.key')" "--state-file=$(Join-Path $LicenseDir 'clock.state')" `
        "--data-dir=$DataDir" "--license-dir=$LicenseDir" "--db-dsn=$Dsn" "--db-user=$DbUser" "--db-pass=$DbPass" `
        "--initial-password-file=$InitialPasswordFile" | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "offline.env generation failed: $Path" }
}

function Hash-Text([string]$Value) {
    $sha = [System.Security.Cryptography.SHA256]::Create()
    $bytes = $sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($Value))
    return -join ($bytes | ForEach-Object { $_.ToString("x2") })
}

function Invoke-Api([string]$Name, [string]$Method, [string]$Route, $Token, $Body, [hashtable]$Headers = @{}) {
    Add-Type -AssemblyName System.Net.Http | Out-Null
    $client = [System.Net.Http.HttpClient]::new()
    $url = "http://127.0.0.1:$Port/index.php?r=$Route"
    $httpMethod = if ($Method -eq "Get") { [System.Net.Http.HttpMethod]::Get } else { [System.Net.Http.HttpMethod]::Post }
    $request = [System.Net.Http.HttpRequestMessage]::new($httpMethod, $url)
    $request.Headers.TryAddWithoutValidation("X-Machine-Code", $MachineCode) | Out-Null
    foreach ($key in $Headers.Keys) {
        $request.Headers.Remove([string]$key) | Out-Null
        $request.Headers.TryAddWithoutValidation([string]$key, [string]$Headers[$key]) | Out-Null
    }
    if ($Token) {
        $request.Headers.Authorization = [System.Net.Http.Headers.AuthenticationHeaderValue]::new("Bearer", $Token)
    }
    if ($null -ne $Body) {
        $json = if ($Body -is [string]) { $Body } else { $Body | ConvertTo-Json -Depth 30 -Compress }
        $request.Content = [System.Net.Http.StringContent]::new($json, [Text.Encoding]::UTF8, "application/json")
    }
    try {
        $response = $client.SendAsync($request).GetAwaiter().GetResult()
        $status = [int]$response.StatusCode
        $text = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
    } catch {
        $status = 0
        $text = $_.Exception.Message
    } finally {
        $client.Dispose(); $request.Dispose()
    }
    $obj = $null
    try { $obj = $text | ConvertFrom-Json } catch { $obj = $null }
    Write-Utf8 (Join-Path $ResponsesDir "$Name.raw.txt") ("HTTP $status`r`n$text")
    $results.Add([pscustomobject]@{ name = $Name; http = $status; body = $text })
    return [pscustomobject]@{ Name = $Name; Status = $status; Body = $obj; Text = $text }
}

function Invoke-PhpTool([string]$ScriptPath, [string[]]$Arguments) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $PhpExe
    $psi.Arguments = "-c `"$PhpIni`" `"$ScriptPath`" " + ($Arguments -join " ")
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process
    $proc.StartInfo = $psi
    $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd()
    $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit()
    $code = [int]$proc.ExitCode
    $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Output = ($out + $err).Trim() }
}

function Set-H5Url([string]$Value) {
    return Invoke-PhpTool $Fixture @(
        "set-h5-url", "--dsn=$Dsn", "--user=$DbUser", "--pass=$DbPass",
        "--shop=$ShopCode", "--value=$Value"
    )
}

function Assert-Api([string]$Name, $Response, [int]$Status, [string]$ErrorCode = "") {
    $ok = ($Response.Status -eq $Status)
    if ($ok -and $ErrorCode -ne "") {
        $ok = ($null -ne $Response.Body) -and ([string]$Response.Body.errorCode -eq $ErrorCode)
    }
    Assert-True $Name $ok ("status=$($Response.Status) expected=$Status errorCode=" +
        $(if ($null -ne $Response.Body) { [string]$Response.Body.errorCode } else { "" }))
}

function New-SignedLicense([string]$Name, $Payload) {
    $payloadFile = Join-Path $OutDir "payload-$Name.json"
    $licenseFile = Join-Path $OutDir "license-$Name.json"
    Write-Utf8 $payloadFile (($Payload | ConvertTo-Json -Depth 30) + "`n")
    & $PhpExe -c $PhpIni $Fixture sign --key-id=off04-test-key `
        "--private-key-file=$(Join-Path $KeysDir 'private.key')" `
        "--payload-file=$payloadFile" "--out=$licenseFile" | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "sign failed: $Name" }
    return [IO.File]::ReadAllText($licenseFile, [Text.Encoding]::UTF8) | ConvertFrom-Json
}

function Import-License([string]$Name, $Payload, [string]$Token) {
    $envelope = New-SignedLicense $Name $Payload
    return Invoke-Api "import-$Name" "Post" "tblgoods/license-import" $Token @{ license = $envelope }
}

function Mysql-Scalar([string]$Sql) {
    $value = & $MysqlExe "--defaults-extra-file=$MysqlCnf" -N -B -e $Sql $DbName
    if ($LASTEXITCODE -ne 0) { throw "mysql query failed: $Sql" }
    return (($value | Out-String).Trim())
}
function Mysql-File([string]$Sql) {
    # JSON payloads contain double quotes; PowerShell 5.1 native argument
    # passing mangles them. Write the SQL and let cmd.exe redirect raw bytes.
    $file = Join-Path $OutDir ("seed-" + [guid]::NewGuid().ToString("N") + ".sql")
    Write-Utf8 $file ($Sql + "`n")
    try {
        $value = & cmd.exe /c "`"$MysqlExe`" --defaults-extra-file=`"$MysqlCnf`" --default-character-set=utf8mb4 -N -B `"$DbName`" < `"$file`""
        if ($LASTEXITCODE -ne 0) { throw "mysql file query failed: $($Sql.Substring(0, [Math]::Min(120, $Sql.Length)))" }
        return (($value | Out-String).Trim())
    } finally {
        Remove-Item -LiteralPath $file -Force -ErrorAction SilentlyContinue
    }
}

# --- preconditions / DB -----------------------------------------------------
foreach ($required in @($PhpExe, $PhpIni, $MysqlExe, $Fixture, (Join-Path $RepoRoot "db/schema.sql"))) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
if (Test-Path -LiteralPath $OutDir) {
    # update-lan-url.php restores the production server.json ACL (SYSTEM/admin +
    # Users:R). As the owning user, re-grant delete rights before cleanup.
    $meSid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    $oldServerJson = Join-Path $OutDir "programdata/config/server.json"
    if (Test-Path -LiteralPath $oldServerJson) {
        & "$env:SystemRoot\System32\icacls.exe" $oldServerJson /grant "*${meSid}:F" /Q 2>$null | Out-Null
    }
    & "$env:SystemRoot\System32\icacls.exe" $OutDir /grant "*${meSid}:(OI)(CI)F" /T /C /Q 2>$null | Out-Null
    Remove-Item -LiteralPath $OutDir -Recurse -Force
}
New-Item -ItemType Directory -Force -Path $OutDir, $ConfigDir, $DataDir, $LicenseDir, $ResponsesDir, $KeysDir | Out-Null

# Credentials file avoids mysql's stderr password warning (PowerShell 5.1
# turns native stderr into a terminating error under ErrorActionPreference=Stop).
$MysqlCnf = Join-Path $OutDir "mysql-client.cnf"
Write-Utf8 $MysqlCnf "[client]`nuser=$DbUser`npassword=$DbPass`nhost=127.0.0.1`nport=3306`n"
& $MysqlExe "--defaults-extra-file=$MysqlCnf" -e "DROP DATABASE IF EXISTS $DbName; CREATE DATABASE $DbName CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
if ($LASTEXITCODE -ne 0) { throw "cannot create test database $DbName" }
$schemaPath = Join-Path $RepoRoot "db/schema.sql"
& cmd.exe /c "`"$MysqlExe`" --defaults-extra-file=`"$MysqlCnf`" `"$DbName`" < `"$schemaPath`""
if ($LASTEXITCODE -ne 0) { throw "schema import failed" }

$keygen = & $PhpExe -c $PhpIni $Fixture keygen "--out-dir=$KeysDir" | ConvertFrom-Json
if ($LASTEXITCODE -ne 0) { throw "keygen failed" }
$components = [ordered]@{
    machineGuid = Hash-Text "OFF04-MACHINE"
    systemVolume = Hash-Text "OFF04-VOLUME"
    baseboardUuid = Hash-Text "OFF04-BOARD"
}
$componentsB = [ordered]@{
    machineGuid = Hash-Text "OTHER-MACHINE"
    systemVolume = Hash-Text "OTHER-VOLUME"
    baseboardUuid = Hash-Text "OTHER-BOARD"
}
$componentsFile = Join-Path $OutDir "components.json"
Write-Utf8 $componentsFile (($components | ConvertTo-Json -Compress) + "`n")
$installationSeed = ([ordered]@{
    schemaVersion = 1; shopCode = $ShopCode; lanUrl = "http://192.168.50.10:8081/"
} | ConvertTo-Json -Compress) + "`n"
Write-Utf8 (Join-Path $ConfigDir "installation.json") $installationSeed
$serverSeed = ([ordered]@{
    url = "http://127.0.0.1:8081/"; lanUrl = "http://192.168.50.10:8081/"; httpPort = 8081
} | ConvertTo-Json -Compress) + "`n"
Write-Utf8 (Join-Path $ConfigDir "server.json") $serverSeed

& $PhpExe -c $PhpIni $Fixture clockkey "--path=$(Join-Path $LicenseDir 'clock.key')" | Out-Null
if ($LASTEXITCODE -ne 0) { throw "clock key generation failed" }
Write-Utf8 $InitialPasswordFile "InitPass123!`n"

& $PhpExe -c $PhpIni $Fixture seed "--dsn=$Dsn" "--user=$DbUser" "--pass=$DbPass" "--shop=$ShopCode" "--h5-url=http://192.168.50.10:8081/" | Out-Null
if ($LASTEXITCODE -ne 0) { throw "seed failed" }

$componentsBFile = Join-Path $OutDir "components-b.json"
Write-Utf8 $componentsBFile (($componentsB | ConvertTo-Json -Compress) + "`n")
$EnvFileB = Join-Path $ConfigDir "offline-b.env"
$EnvFileBackup = Join-Path $ConfigDir "offline.orig.env"
Write-OfflineEnv $EnvFile $componentsFile
Write-OfflineEnv $EnvFileB $componentsBFile

$env:LSF_OFFLINE_ENV = $EnvFile
$env:LSF_INITIAL_PASSWORD_FILE = $InitialPasswordFile
$fakeBackupScript = Join-Path $OutDir "fake-backup-now.ps1"
$fakeBackupCode = @'
param([string]$InstallRoot, [string]$DataRoot, [switch]$Json)
$result = [ordered]@{
    ok = $true; container = "fake-manual.lsfbak"; mode = "local-only"
    containerSha256 = ("b" * 64); files = 1; trigger = "manual"
    at = (Get-Date).ToString("o")
}
$dir = Join-Path $DataRoot "diagnostics"
if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
[IO.File]::WriteAllText((Join-Path $dir "backup-report.json"), ($result | ConvertTo-Json -Compress),
    (New-Object System.Text.UTF8Encoding($false)))
Write-Output ($result | ConvertTo-Json -Compress)
exit 0
'@
Write-Utf8 $fakeBackupScript ($fakeBackupCode + "`n")
$env:LSF_BACKUP_NOW_SCRIPT = $fakeBackupScript
if ($UseStagedBackend) {
    # Prove the installed layout: sanitized config/db.php must read DB
    # credentials from the quoted offline.env, not from process env.
    Remove-Item Env:DB_DSN -ErrorAction SilentlyContinue
    Remove-Item Env:DB_USER -ErrorAction SilentlyContinue
    Remove-Item Env:DB_PASS -ErrorAction SilentlyContinue
} else {
    $env:DB_DSN = $Dsn
    $env:DB_USER = $DbUser
    $env:DB_PASS = $DbPass
}

$serverOut = Join-Path $OutDir "php-server.out.log"
$serverErr = Join-Path $OutDir "php-server.err.log"
$server = Start-Process -FilePath $PhpExe -ArgumentList @("-c", $PhpIni, "-S", "127.0.0.1:$Port", "-t", "web") `
    -WorkingDirectory $Backend -PassThru -WindowStyle Hidden `
    -RedirectStandardOutput $serverOut -RedirectStandardError $serverErr

try {
    $healthy = $false
    for ($i = 0; $i -lt 40; $i++) {
        Start-Sleep -Milliseconds 250
        try {
            $r = Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:$Port/index.php?r=tblgoods/ping" -TimeoutSec 2
            if ($r.StatusCode -eq 200) { $healthy = $true; break }
        } catch { }
    }
    if (-not $healthy) { throw "PHP server did not become healthy (see $serverErr)" }

    $owner = "off04-owner-token"
    $manager = "off04-manager-token"
    $admin = "off04-admin-token"
    $staff = "off04-staff-token"
    $exportRoute = "tblgoods/reportexport"
    $businessRoute = "tblgoods/boss-dashboard"

    # 1. LICENSE_ENFORCEMENT=1: no license => business/export 403.
    $r = Invoke-Api "no-license-business-owner" "Post" $businessRoute $owner @{}
    Assert-Api "no-license-business-owner" $r 403 "E_LICENSE_NOT_ACTIVATED"
    foreach ($role in @(@("owner", $owner), @("manager", $manager), @("admin", $admin))) {
        $r = Invoke-Api "no-license-export-$($role[0])" "Post" $exportRoute $role[1] @{ range = "today" }
        Assert-Api "no-license-export-$($role[0])" $r 403 "E_LICENSE_NOT_ACTIVATED"
    }
    $r = Invoke-Api "no-license-export-staff" "Post" $exportRoute $staff @{ range = "today" }
    Assert-Api "no-license-export-staff" $r 403 "E_EXPORT_ROLE"
    $r = Invoke-Api "no-license-print" "Post" "tblgoods/printer-test" $owner @{ id = 0 }
    Assert-Api "no-license-print" $r 403 "E_LICENSE_NOT_ACTIVATED"
    $r = Invoke-Api "no-license-kds-poll" "Post" "tblgoods/kds-poll" "" @{} @{
        "X-Kds-Token" = "off04-kds-token"; "X-Machine-Code" = "OFF04-KDS" }
    Assert-Api "no-license-kds-poll" $r 403 "E_LICENSE_NOT_ACTIVATED"

    # 2. installation_id / fingerprint / request-code.
    $r = Invoke-Api "request-code" "Post" "tblgoods/license-request-code" $admin @{}
    Assert-Api "request-code-http" $r 200
    $requestPayload = $null
    if ($null -ne $r.Body -and $null -ne $r.Body.data) {
        try {
            $decoded = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String([string]$r.Body.data.requestCode))
            $requestPayload = $decoded | ConvertFrom-Json
        } catch { $requestPayload = $null }
    }
    Assert-True "request-code-installation" ($null -ne $requestPayload -and [string]$requestPayload.installationId -eq $InstallationId)
    Assert-True "request-code-fingerprint" ($null -ne $requestPayload -and
        [int]$requestPayload.hardwareFingerprint.matchMin -eq 2 -and
        [string]$requestPayload.hardwareFingerprint.components.machineGuid -eq [string]$components.machineGuid)

    # Request-code must use local components, not body-supplied ones.
    $r = Invoke-Api "request-code-body-override" "Post" "tblgoods/license-request-code" $admin @{
        hardwareFingerprintComponents = $componentsB }
    $overridePayload = $null
    try {
        $decoded = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String([string]$r.Body.data.requestCode))
        $overridePayload = $decoded | ConvertFrom-Json
    } catch { $overridePayload = $null }
    Assert-True "request-code-ignores-body-components" ($null -ne $overridePayload -and
        [string]$overridePayload.hardwareFingerprint.components.machineGuid -eq [string]$components.machineGuid)

    $r = Invoke-Api "import-before-license-malformed" "Post" "tblgoods/license-import" $admin @{ license = @{} }
    Assert-Api "recovery-import-reachable-without-license" $r 400 "E_LICENSE_ENVELOPE_INVALID"

    # 3. First-login password change, then license-import remains reachable.
    $login = Invoke-Api "login-admin1" "Post" "tblgoods/login" "" @{ employeeNo = "ADMIN1"; password = "InitPass123!" }
    Assert-Api "login-admin1" $login 200
    $admin1Token = if ($null -ne $login.Body) { [string]$login.Body.token } else { "" }
    Assert-True "login-must-change" ($null -ne $login.Body -and [bool]$login.Body.mustChangePassword)
    $r = Invoke-Api "must-change-business" "Post" $businessRoute $admin1Token @{}
    Assert-Api "must-change-business" $r 403 "E_PASSWORD_CHANGE_REQUIRED"
    $r = Invoke-Api "change-password-wrong" "Post" "tblgoods/change-password" $admin1Token @{
        oldPassword = "WrongPass123!"; newPassword = "NewPass1234!" }
    Assert-Api "change-password-wrong" $r 401 "E_PASSWORD_INVALID"
    $r = Invoke-Api "change-password-ok" "Post" "tblgoods/change-password" $admin1Token @{
        oldPassword = "InitPass123!"; newPassword = "NewPass1234!" }
    Assert-Api "change-password-ok" $r 200
    Assert-True "initial-password-file-deleted" (-not (Test-Path -LiteralPath $InitialPasswordFile))
    $r = Invoke-Api "import-after-password-change" "Post" "tblgoods/license-import" $admin1Token @{ license = @{} }
    Assert-Api "import-after-password-change" $r 400 "E_LICENSE_ENVELOPE_INVALID"

    # 4. Trial import: base.trial + scan_order + tablet/kds seats.
    $now = [DateTime]::UtcNow
    $fmt = "yyyy-MM-ddTHH:mm:ssZ"
    $nowIso = $now.ToString($fmt)
    $fromIso = $now.AddHours(-1).ToString($fmt)
    $trialToIso = $now.AddDays(7).ToString($fmt)

    # A body-supplied fingerprint must never override the local one.
    $fpBypassPayload = [ordered]@{
        licenseNo = "OFF04-FP-BYPASS"; deploymentMode = "offline"; installationId = $InstallationId
        customerName = "Bypass"; status = "active"; sequence = 1; issuedAt = $nowIso
        catalogVersion = 1; software = [ordered]@{ licenseType = "lifetime"; upgradeMode = "lifetime" }
        hardwareFingerprint = [ordered]@{ version = 1; algorithm = "sha256"; matchMin = 2; components = $componentsB }
        entitlements = @(
            [ordered]@{ code = "base.lifetime"; billingMode = "perpetual"; quantity = 1; validFrom = $fromIso; validUntil = $null; status = "active" }
        )
    }
    $fpBypassEnvelope = New-SignedLicense "fp-bypass" $fpBypassPayload
    $r = Invoke-Api "import-fp-bypass" "Post" "tblgoods/license-import" $manager @{
        license = $fpBypassEnvelope; hardwareFingerprintComponents = $componentsB }
    Assert-Api "import-ignores-body-fingerprint" $r 400 "E_LICENSE_FINGERPRINT_MISMATCH"

    $trialPayload = [ordered]@{
        licenseNo = "OFF04-TRIAL-001"; deploymentMode = "offline"; installationId = $InstallationId
        customerName = "OFF-04 Trial"; status = "active"; sequence = 1; issuedAt = $nowIso
        catalogVersion = 1; software = [ordered]@{ licenseType = "trial"; upgradeMode = "lifetime" }
        hardwareFingerprint = [ordered]@{ version = 1; algorithm = "sha256"; matchMin = 2; components = $components }
        entitlements = @(
            [ordered]@{ code = "base.trial"; billingMode = "trial"; quantity = 1; validFrom = $fromIso; validUntil = $trialToIso; status = "active" },
            [ordered]@{ code = "scan_order"; billingMode = "annual_subscription"; quantity = 1; validFrom = $fromIso; validUntil = $trialToIso; status = "active" },
            [ordered]@{ code = "tablet_seat"; billingMode = "perpetual_device"; quantity = 1; validFrom = $fromIso; validUntil = $null; status = "active" },
            [ordered]@{ code = "kds_seat"; billingMode = "perpetual_device"; quantity = 1; validFrom = $fromIso; validUntil = $null; status = "active" }
        )
    }
    $r = Import-License "trial" $trialPayload $manager
    Assert-True "trial-import" ([string]$r.Body.code -eq "200") ([string]$r.Body.message)
    $summary = Invoke-Api "summary-trial" "Post" "tblgoods/license-summary" $manager @{}
    Assert-True "trial-status-active" ([string]$summary.Body.data.status -eq "active") ([string]$summary.Body.data.status)
    Assert-True "trial-effective-now" (-not [string]::IsNullOrWhiteSpace([string]$summary.Body.data.effectiveNow))
    $r = Invoke-Api "diagnostics-admin" "Post" "tblgoods/license-diagnostics" $admin @{}
    Assert-True "diagnostics-effective-now" ([string]$r.Body.code -eq "200" -and
        -not [string]::IsNullOrWhiteSpace([string]$r.Body.data.effectiveNow)) ([string]$r.Body.message)
    Assert-True "diagnostics-clock-source" ($null -ne $r.Body.data.clockSource) ([string]$r.Body.data.clockSource)
    $r = Invoke-Api "diagnostics-staff" "Post" "tblgoods/license-diagnostics" $staff @{}
    Assert-Api "diagnostics-staff" $r 403 "E_LICENSE_ADMIN_REQUIRED"
    $r = Invoke-Api "trial-business-owner" "Post" $businessRoute $owner @{}
    Assert-Api "trial-business-owner" $r 200
    $r = Invoke-Api "trial-business-staff" "Post" $businessRoute $staff @{}
    Assert-Api "trial-business-staff" $r 200
    foreach ($role in @(@("owner", $owner), @("manager", $manager), @("admin", $admin))) {
        $r = Invoke-Api "trial-export-$($role[0])" "Post" $exportRoute $role[1] @{ range = "today" }
        Assert-Api "trial-export-$($role[0])" $r 200
    }
    $r = Invoke-Api "trial-export-staff" "Post" $exportRoute $staff @{ range = "today" }
    Assert-Api "trial-export-staff" $r 403 "E_EXPORT_ROLE"

    # 4b. OFF-05 LAN/table QR: h5_order_url drives the QR base; the token opens a
    # shop/table-bound H5 session only when scan_order is licensed.
    $h5BaseUrl = "http://192.168.50.10:8081/"
    $r = Invoke-Api "table-qr-owner" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-Api "table-qr-owner" $r 200
    $h5Base = [string]$r.Body.data.h5Base
    Assert-True "table-qr-h5-base" ($h5Base -eq "http://192.168.50.10:8081/index.html") "h5Base=$h5Base"
    $qrTables = @($r.Body.data.areas | ForEach-Object { $_.tables } | ForEach-Object { $_ })
    Assert-True "table-qr-count" ($qrTables.Count -eq 3) "count=$($qrTables.Count)"
    $qrUrl = [string]($qrTables | Select-Object -First 1).url
    Assert-True "table-qr-lan-url" ($qrUrl -match '^http://192\.168\.50\.10:8081/index\.html#/pages/index/index\?qrToken=') "url=$qrUrl"
    $tokenMatch = [regex]::Match($qrUrl, 'qrToken=([^&]+)')
    Assert-True "table-qr-token-present" $tokenMatch.Success "url=$qrUrl"
    $qrToken = if ($tokenMatch.Success) { [Uri]::UnescapeDataString($tokenMatch.Groups[1].Value) } else { "" }
    $r = Invoke-Api "h5-session-open" "Post" "tblgoods/h5-session-open" "" @{ qrToken = $qrToken }
    Assert-True "h5-session-open" ([string]$r.Body.code -eq "200" -and
        -not [string]::IsNullOrWhiteSpace([string]$r.Body.data.sessionToken)) ([string]$r.Body.message)
    Assert-True "h5-session-scan-order" ([bool]$r.Body.data.scanOrderAllowed -eq $true) "scanOrderAllowed=$($r.Body.data.scanOrderAllowed)"
    Assert-True "h5-session-shop-bound" ([string]$r.Body.data.shopCode -eq $ShopCode -and [int]$r.Body.data.tableId -gt 0) "shop=$($r.Body.data.shopCode) table=$($r.Body.data.tableId)"
    $r = Invoke-Api "h5-session-open-missing-token" "Post" "tblgoods/h5-session-open" "" @{}
    Assert-True "h5-session-open-missing-token" ([string]$r.Body.code -eq "400" -and
        [string]$r.Body.errorCode -eq "E_TABLE_QR_REQUIRED") ([string]$r.Body.errorCode)

    # 4a-b. A missing or loopback h5_order_url must not fall back to the request
    # host (localhost QR labels); rotation must not run before the base is valid.
    $qrTable = @($qrTables)[0]
    $qrTableId = [int]$qrTable.id
    $originalQrUrl = [string]$qrTable.url
    $set = Set-H5Url ""
    Assert-True "h5-url-clear" ($set.ExitCode -eq 0) "exit=$($set.ExitCode) out=$($set.Output)"
    $r = Invoke-Api "table-qr-empty-h5url" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "table-qr-empty-h5url" ([string]$r.Body.code -eq "503" -and
        [string]$r.Body.errorCode -eq "E_H5_ORDER_URL_NOT_CONFIGURED") "code=$($r.Body.code) errorCode=$($r.Body.errorCode)"
    $r = Invoke-Api "table-qr-rotate-empty-h5url" "Post" "tblgoods/boss-table-qr-rotate" $owner @{ tableId = $qrTableId }
    Assert-True "table-qr-rotate-empty-h5url" ([string]$r.Body.code -eq "503" -and
        [string]$r.Body.errorCode -eq "E_H5_ORDER_URL_NOT_CONFIGURED") "code=$($r.Body.code) errorCode=$($r.Body.errorCode)"

    $set = Set-H5Url "http://127.0.0.1:8081/"
    Assert-True "h5-url-set-loopback" ($set.ExitCode -eq 0) "exit=$($set.ExitCode) out=$($set.Output)"
    $r = Invoke-Api "table-qr-loopback-h5url" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "table-qr-loopback-h5url" ([string]$r.Body.code -eq "503" -and
        [string]$r.Body.errorCode -eq "E_H5_ORDER_URL_LOOPBACK") "code=$($r.Body.code) errorCode=$($r.Body.errorCode)"
    $r = Invoke-Api "table-qr-rotate-loopback-h5url" "Post" "tblgoods/boss-table-qr-rotate" $owner @{ tableId = $qrTableId }
    Assert-True "table-qr-rotate-loopback-h5url" ([string]$r.Body.code -eq "503" -and
        [string]$r.Body.errorCode -eq "E_H5_ORDER_URL_LOOPBACK") "code=$($r.Body.code) errorCode=$($r.Body.errorCode)"

    $set = Set-H5Url "http://192.168.50.10:8081/"
    Assert-True "h5-url-restore" ($set.ExitCode -eq 0) "exit=$($set.ExitCode) out=$($set.Output)"
    $r = Invoke-Api "table-qr-after-failed-rotate" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-Api "table-qr-after-failed-rotate" $r 200
    $restoredUrl = [string]((@($r.Body.data.areas | ForEach-Object { $_.tables } | ForEach-Object { $_ }) |
        Where-Object { [int]$_.id -eq $qrTableId } | Select-Object -First 1).url)
    Assert-True "table-qr-token-not-rotated" ($restoredUrl -eq $originalQrUrl) "before=$originalQrUrl after=$restoredUrl"

    $dineMode = -join @([char]0x5802, [char]0x98DF)
    $r = Invoke-Api "dine-setting-reject-loopback" "Post" "tblgoods/boss-dine-setting-save" $manager @{
        dineModes = @($dineMode); payTiming = "prepay"; h5Url = "http://127.0.0.1:8081/"
    }
    Assert-True "dine-setting-reject-loopback" ([string]$r.Body.code -eq "400" -and
        [string]$r.Body.errorCode -eq "E_H5_URL_LOOPBACK") "code=$($r.Body.code) errorCode=$($r.Body.errorCode)"
    $r = Invoke-Api "dine-setting-accept-lan" "Post" "tblgoods/boss-dine-setting-save" $manager @{
        dineModes = @($dineMode); payTiming = "prepay"; h5Url = "http://192.168.50.10:8081/"
    }
    Assert-True "dine-setting-accept-lan" ([string]$r.Body.code -eq "200") "code=$($r.Body.code) message=$($r.Body.message)"

    # 4c. LAN IP change: update h5_order_url/server.json/installation.json and
    # regenerate table QR URLs without changing the QR token or shop binding.
    $journalPath = Join-Path $ConfigDir "lan-update.journal.json"
    $update = Invoke-PhpTool (Join-Path $RepoRoot "offline/scripts/update-lan-url.php") @(
        "--data-root=$ProgramData", "--lan-ip=192.168.50.11", "--http-port=8081", "--shop=$ShopCode", "--json"
    )
    Write-Utf8 (Join-Path $ResponsesDir "lan-url-update.txt") $update.Output
    Assert-True "lan-url-update-exit" ($update.ExitCode -eq 0) "exit=$($update.ExitCode) out=$($update.Output)"
    $updateJson = $null
    try { $updateJson = $update.Output | ConvertFrom-Json } catch { }
    Assert-True "lan-url-update-old" ($null -ne $updateJson -and [string]$updateJson.oldUrl -eq "http://192.168.50.10:8081/") "old=$($updateJson.oldUrl)"
    Assert-True "lan-url-update-new" ($null -ne $updateJson -and [string]$updateJson.lanUrl -eq "http://192.168.50.11:8081/" -and
        [bool]$updateJson.serverJsonAclOk) "json=$($update.Output)"
    $r = Invoke-Api "table-qr-after-ip-change" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-Api "table-qr-after-ip-change" $r 200
    Assert-True "table-qr-after-ip-change-base" ([string]$r.Body.data.h5Base -eq "http://192.168.50.11:8081/index.html") "h5Base=$($r.Body.data.h5Base)"
    $qrAfter = [string]((@($r.Body.data.areas | ForEach-Object { $_.tables } | ForEach-Object { $_ }) | Select-Object -First 1).url)
    Assert-True "table-qr-after-ip-change-url" ($qrAfter -match '^http://192\.168\.50\.11:8081/index\.html#/pages/index/index\?qrToken=') "url=$qrAfter"
    $serverAfter = [IO.File]::ReadAllText((Join-Path $ConfigDir "server.json"), [Text.Encoding]::UTF8) | ConvertFrom-Json
    Assert-True "server-json-after-ip-change" ([string]$serverAfter.url -eq "http://127.0.0.1:8081/" -and
        [string]$serverAfter.lanUrl -eq "http://192.168.50.11:8081/") "url=$($serverAfter.url) lan=$($serverAfter.lanUrl)"
    $installationAfter = [IO.File]::ReadAllText((Join-Path $ConfigDir "installation.json"), [Text.Encoding]::UTF8) | ConvertFrom-Json
    Assert-True "installation-after-ip-change" ([string]$installationAfter.lanIp -eq "192.168.50.11" -and
        [string]$installationAfter.lanUrl -eq "http://192.168.50.11:8081/") "lan=$($installationAfter.lanIp) url=$($installationAfter.lanUrl)"
    Assert-True "lan-url-update-no-journal" (-not (Test-Path -LiteralPath $journalPath)) "journalPresent=$(Test-Path -LiteralPath $journalPath)"

    # 4d. Transactional failure: read-only installation.json must roll back the
    # DB/server.json and leave no journal behind.
    $updateTool = Join-Path $RepoRoot "offline/scripts/update-lan-url.php"
    $installationFile = Join-Path $ConfigDir "installation.json"
    # The normal 4c update applied the production server.json ACL (Users:R).
    # The non-elevated test process needs its own write ACE for the remaining
    # transaction tests; LSF_LAN_UPDATE_TEST keeps it from being reset.
    Grant-ServerJsonWrite (Join-Path $ConfigDir "server.json")
    $env:LSF_LAN_UPDATE_TEST = "1"
    $serverFile = Join-Path $ConfigDir "server.json"
    $installationBackup = [IO.File]::ReadAllText($installationFile, [Text.Encoding]::UTF8)

    # 4d-0. installation.json is required: missing or invalid JSON must fail
    # before the DB transaction, leaving DB/server.json and the journal untouched.
    Remove-Item -LiteralPath $installationFile -Force
    $missingInstallation = Invoke-PhpTool $updateTool @(
        "--data-root=$ProgramData", "--lan-ip=192.168.50.12", "--http-port=8081", "--shop=$ShopCode", "--test-mode", "--json"
    )
    Write-Utf8 (Join-Path $ResponsesDir "lan-url-update-missing-installation.txt") $missingInstallation.Output
    Assert-True "lan-update-missing-installation-fails" ($missingInstallation.ExitCode -eq 2 -and
        $missingInstallation.Output -match "installation\.json") "exit=$($missingInstallation.ExitCode) out=$($missingInstallation.Output)"
    Assert-True "lan-update-missing-installation-no-journal" (-not (Test-Path -LiteralPath $journalPath)) "journalPresent=$(Test-Path -LiteralPath $journalPath)"
    Assert-True "lan-update-missing-installation-not-created" (-not (Test-Path -LiteralPath $installationFile)) "installationPresent=$(Test-Path -LiteralPath $installationFile)"
    $r = Invoke-Api "table-qr-after-missing-installation" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "lan-update-missing-installation-db-unchanged" ([string]$r.Body.data.h5Base -eq "http://192.168.50.11:8081/index.html") "h5Base=$($r.Body.data.h5Base)"
    $serverAfterMissingInstallation = Read-Json $serverFile
    Assert-True "lan-update-missing-installation-server-unchanged" ([string]$serverAfterMissingInstallation.lanUrl -eq "http://192.168.50.11:8081/") "lanUrl=$($serverAfterMissingInstallation.lanUrl)"
    Write-Utf8 $installationFile $installationBackup

    Write-Utf8 $installationFile "{ not valid json"
    $invalidInstallation = Invoke-PhpTool $updateTool @(
        "--data-root=$ProgramData", "--lan-ip=192.168.50.12", "--http-port=8081", "--shop=$ShopCode", "--test-mode", "--json"
    )
    Write-Utf8 (Join-Path $ResponsesDir "lan-url-update-invalid-installation.txt") $invalidInstallation.Output
    Assert-True "lan-update-invalid-installation-fails" ($invalidInstallation.ExitCode -eq 2 -and
        $invalidInstallation.Output -match "installation\.json is not a JSON object") "exit=$($invalidInstallation.ExitCode) out=$($invalidInstallation.Output)"
    Assert-True "lan-update-invalid-installation-no-journal" (-not (Test-Path -LiteralPath $journalPath)) "journalPresent=$(Test-Path -LiteralPath $journalPath)"
    Assert-True "lan-update-invalid-installation-preserved" (([IO.File]::ReadAllText($installationFile, [Text.Encoding]::UTF8)) -eq "{ not valid json") "installationPresent=$(Test-Path -LiteralPath $installationFile)"
    $r = Invoke-Api "table-qr-after-invalid-installation" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "lan-update-invalid-installation-db-unchanged" ([string]$r.Body.data.h5Base -eq "http://192.168.50.11:8081/index.html") "h5Base=$($r.Body.data.h5Base)"
    $serverAfterInvalidInstallation = Read-Json $serverFile
    Assert-True "lan-update-invalid-installation-server-unchanged" ([string]$serverAfterInvalidInstallation.lanUrl -eq "http://192.168.50.11:8081/") "lanUrl=$($serverAfterInvalidInstallation.lanUrl)"
    Write-Utf8 $installationFile $installationBackup

    # 4d-1. Failure at the first file replacement (read-only server.json):
    # DB must roll back and no journal/partial installation change may remain.
    Set-ItemProperty -LiteralPath $serverFile -Name IsReadOnly -Value $true
    try {
        $failedServer = Invoke-PhpTool $updateTool @(
            "--data-root=$ProgramData", "--lan-ip=192.168.50.12", "--http-port=8081", "--shop=$ShopCode", "--test-mode", "--json"
        )
    } finally {
        Set-ItemProperty -LiteralPath $serverFile -Name IsReadOnly -Value $false
    }
    Write-Utf8 (Join-Path $ResponsesDir "lan-url-update-readonly-server.txt") $failedServer.Output
    Assert-True "lan-update-readonly-server-fails" ($failedServer.ExitCode -eq 2 -and $failedServer.Output -match "server.json atomically") "exit=$($failedServer.ExitCode) out=$($failedServer.Output)"
    Assert-True "lan-update-readonly-server-no-journal" (-not (Test-Path -LiteralPath $journalPath)) "journalPresent=$(Test-Path -LiteralPath $journalPath)"
    $r = Invoke-Api "table-qr-after-readonly-server-failure" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "lan-update-readonly-server-db-rollback" ([string]$r.Body.data.h5Base -eq "http://192.168.50.11:8081/index.html") "h5Base=$($r.Body.data.h5Base)"
    $serverRollbackFirst = Read-Json $serverFile
    $installationRollbackFirst = Read-Json $installationFile
    Assert-True "lan-update-readonly-server-files-unchanged" ([string]$serverRollbackFirst.lanUrl -eq "http://192.168.50.11:8081/" -and
        [string]$installationRollbackFirst.lanUrl -eq "http://192.168.50.11:8081/") "server=$($serverRollbackFirst.lanUrl) installation=$($installationRollbackFirst.lanUrl)"
    Set-ItemProperty -LiteralPath $installationFile -Name IsReadOnly -Value $true
    try {
        $failedUpdate = Invoke-PhpTool $updateTool @(
            "--data-root=$ProgramData", "--lan-ip=192.168.50.12", "--http-port=8081", "--shop=$ShopCode", "--test-mode", "--json"
        )
    } finally {
        Set-ItemProperty -LiteralPath $installationFile -Name IsReadOnly -Value $false
    }
    Write-Utf8 (Join-Path $ResponsesDir "lan-url-update-readonly.txt") $failedUpdate.Output
    Assert-True "lan-update-readonly-fails" ($failedUpdate.ExitCode -eq 2) "exit=$($failedUpdate.ExitCode) out=$($failedUpdate.Output)"
    Assert-True "lan-update-readonly-no-journal" (-not (Test-Path -LiteralPath $journalPath)) "journalPresent=$(Test-Path -LiteralPath $journalPath)"
    $r = Invoke-Api "table-qr-after-readonly-failure" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "lan-update-readonly-db-rollback" ([string]$r.Body.data.h5Base -eq "http://192.168.50.11:8081/index.html") "h5Base=$($r.Body.data.h5Base)"
    $serverRollback = Read-Json (Join-Path $ConfigDir "server.json")
    $installationRollback = Read-Json $installationFile
    Assert-True "lan-update-readonly-server-rollback" ([string]$serverRollback.lanUrl -eq "http://192.168.50.11:8081/") "lanUrl=$($serverRollback.lanUrl)"
    Assert-True "lan-update-readonly-installation-rollback" ([string]$installationRollback.lanUrl -eq "http://192.168.50.11:8081/") "lanUrl=$($installationRollback.lanUrl)"

    # 4e. Crash after server.json replacement: the journal is left behind and
    # recovery restores the DB/server.json/installation.json old state.
    $killed = Invoke-PhpTool $updateTool @(
        "--data-root=$ProgramData", "--lan-ip=192.168.50.13", "--http-port=8081", "--shop=$ShopCode",
        "--test-mode", "--test-kill-after=server", "--json"
    )
    Write-Utf8 (Join-Path $ResponsesDir "lan-url-update-kill-server.txt") $killed.Output
    Assert-True "lan-update-kill-server-exit" ($killed.ExitCode -ne 0) "exit=$($killed.ExitCode)"
    Assert-True "lan-update-kill-server-journal" (Test-Path -LiteralPath $journalPath) "journalPresent=$(Test-Path -LiteralPath $journalPath)"
    $serverKilled = Read-Json (Join-Path $ConfigDir "server.json")
    $installationKilled = Read-Json $installationFile
    Assert-True "lan-update-kill-server-server-new" ([string]$serverKilled.lanUrl -eq "http://192.168.50.13:8081/") "lanUrl=$($serverKilled.lanUrl)"
    Assert-True "lan-update-kill-server-installation-old" ([string]$installationKilled.lanUrl -eq "http://192.168.50.11:8081/") "lanUrl=$($installationKilled.lanUrl)"
    # Recovery must recreate installation.json from the journal even if it was
    # deleted after the interrupted update.
    Remove-Item -LiteralPath $installationFile -Force
    Assert-True "lan-update-kill-server-installation-deleted" (-not (Test-Path -LiteralPath $installationFile)) "installationPresent=$(Test-Path -LiteralPath $installationFile)"
    $r = Invoke-Api "table-qr-after-kill-server" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "lan-update-kill-server-db-old" ([string]$r.Body.data.h5Base -eq "http://192.168.50.11:8081/index.html") "h5Base=$($r.Body.data.h5Base)"
    $recover = Invoke-PhpTool $updateTool @("--data-root=$ProgramData", "--recover-only", "--test-mode", "--json")
    Write-Utf8 (Join-Path $ResponsesDir "lan-url-recover-server.txt") $recover.Output
    Assert-True "lan-update-recover-after-server-kill" ($recover.ExitCode -eq 0 -and $recover.Output -match '"recovered": true' -and
        $recover.Output -match "rolled-back-old-state") "exit=$($recover.ExitCode) out=$($recover.Output)"
    Assert-True "lan-update-recover-server-no-journal" (-not (Test-Path -LiteralPath $journalPath)) "journalPresent=$(Test-Path -LiteralPath $journalPath)"
    Assert-True "lan-update-recover-server-installation-recreated" (Test-Path -LiteralPath $installationFile) "installationPresent=$(Test-Path -LiteralPath $installationFile)"
    $serverRecovered = Read-Json (Join-Path $ConfigDir "server.json")
    $installationRecovered = Read-Json $installationFile
    Assert-True "lan-update-recover-server-files" ([string]$serverRecovered.lanUrl -eq "http://192.168.50.11:8081/" -and
        [string]$installationRecovered.lanUrl -eq "http://192.168.50.11:8081/") "server=$($serverRecovered.lanUrl) installation=$($installationRecovered.lanUrl)"
    $r = Invoke-Api "table-qr-after-server-kill-recovery" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "lan-update-recover-server-db-old" ([string]$r.Body.data.h5Base -eq "http://192.168.50.11:8081/index.html") "h5Base=$($r.Body.data.h5Base)"

    # 4f. Crash after the DB commit but before the committed-journal marker:
    # recovery must compensate the committed DB/files back to the old state.
    $killedCommit = Invoke-PhpTool $updateTool @(
        "--data-root=$ProgramData", "--lan-ip=192.168.50.14", "--http-port=8081", "--shop=$ShopCode",
        "--test-mode", "--test-kill-after=commit", "--json"
    )
    Write-Utf8 (Join-Path $ResponsesDir "lan-url-update-kill-commit.txt") $killedCommit.Output
    Assert-True "lan-update-kill-commit-exit" ($killedCommit.ExitCode -ne 0) "exit=$($killedCommit.ExitCode)"
    Assert-True "lan-update-kill-commit-journal" (Test-Path -LiteralPath $journalPath) "journalPresent=$(Test-Path -LiteralPath $journalPath)"
    $serverCommit = Read-Json (Join-Path $ConfigDir "server.json")
    $installationCommit = Read-Json $installationFile
    Assert-True "lan-update-kill-commit-new" ([string]$serverCommit.lanUrl -eq "http://192.168.50.14:8081/" -and
        [string]$installationCommit.lanUrl -eq "http://192.168.50.14:8081/") "server=$($serverCommit.lanUrl) installation=$($installationCommit.lanUrl)"
    $r = Invoke-Api "table-qr-after-kill-commit" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "lan-update-kill-commit-db-new" ([string]$r.Body.data.h5Base -eq "http://192.168.50.14:8081/index.html") "h5Base=$($r.Body.data.h5Base)"
    $recoverCommit = Invoke-PhpTool $updateTool @("--data-root=$ProgramData", "--recover-only", "--test-mode", "--json")
    Write-Utf8 (Join-Path $ResponsesDir "lan-url-recover-commit.txt") $recoverCommit.Output
    Assert-True "lan-update-recover-after-commit-kill" ($recoverCommit.ExitCode -eq 0 -and $recoverCommit.Output -match '"recovered": true') "exit=$($recoverCommit.ExitCode) out=$($recoverCommit.Output)"
    Assert-True "lan-update-recover-commit-no-journal" (-not (Test-Path -LiteralPath $journalPath)) "journalPresent=$(Test-Path -LiteralPath $journalPath)"
    $serverRecoveredCommit = Read-Json (Join-Path $ConfigDir "server.json")
    $installationRecoveredCommit = Read-Json $installationFile
    Assert-True "lan-update-recover-commit-files" ([string]$serverRecoveredCommit.lanUrl -eq "http://192.168.50.11:8081/" -and
        [string]$installationRecoveredCommit.lanUrl -eq "http://192.168.50.11:8081/") "server=$($serverRecoveredCommit.lanUrl) installation=$($installationRecoveredCommit.lanUrl)"
    $r = Invoke-Api "table-qr-after-commit-kill-recovery" "Post" "tblgoods/boss-table-qr" $owner @{}
    Assert-True "lan-update-recover-commit-db-old" ([string]$r.Body.data.h5Base -eq "http://192.168.50.11:8081/index.html") "h5Base=$($r.Body.data.h5Base)"
    Remove-Item Env:LSF_LAN_UPDATE_TEST -ErrorAction SilentlyContinue

    # 5. Base + entitlement renewal (complete signed files).
    $basePayload = [ordered]@{
        licenseNo = "OFF04-BASE-001"; deploymentMode = "offline"; installationId = $InstallationId
        customerName = "OFF-04 Base"; status = "active"; sequence = 2; issuedAt = $nowIso
        catalogVersion = 1; software = [ordered]@{ licenseType = "lifetime"; upgradeMode = "lifetime" }
        hardwareFingerprint = [ordered]@{ version = 1; algorithm = "sha256"; matchMin = 2; components = $components }
        entitlements = @(
            [ordered]@{ code = "base.lifetime"; billingMode = "perpetual"; quantity = 1; validFrom = $nowIso; validUntil = $null; status = "active" },
            [ordered]@{ code = "scan_order"; billingMode = "annual_subscription"; quantity = 1; validFrom = $nowIso; validUntil = $now.AddYears(1).ToString($fmt); status = "active" },
            [ordered]@{ code = "tablet_seat"; billingMode = "perpetual_device"; quantity = 1; validFrom = $nowIso; validUntil = $null; status = "active" },
            [ordered]@{ code = "kds_seat"; billingMode = "perpetual_device"; quantity = 1; validFrom = $nowIso; validUntil = $null; status = "active" }
        )
    }
    $r = Import-License "base" $basePayload $manager
    Assert-True "base-import" ([string]$r.Body.code -eq "200") ([string]$r.Body.message)
    $entPayload = Copy-Map $basePayload
    $entPayload["licenseNo"] = "OFF04-ENT-001"
    $entPayload["sequence"] = 3
    $entPayload["entitlements"] = @(
        [ordered]@{ code = "base.lifetime"; billingMode = "perpetual"; quantity = 1; validFrom = $nowIso; validUntil = $null; status = "active" },
        [ordered]@{ code = "scan_order"; billingMode = "annual_subscription"; quantity = 1; validFrom = $nowIso; validUntil = $now.AddYears(2).ToString($fmt); status = "active" },
        [ordered]@{ code = "tablet_seat"; billingMode = "perpetual_device"; quantity = 1; validFrom = $nowIso; validUntil = $null; status = "active" },
        [ordered]@{ code = "kds_seat"; billingMode = "perpetual_device"; quantity = 2; validFrom = $nowIso; validUntil = $null; status = "active" }
    )
    $r = Import-License "entitlements" $entPayload $manager
    Assert-True "entitlement-import" ([string]$r.Body.code -eq "200") ([string]$r.Body.message)
    $summary = Invoke-Api "summary-entitlements" "Post" "tblgoods/license-summary" $manager @{}
    Assert-True "entitlement-kds-quantity" ([int]$summary.Body.data.entitlements.kds_seat.quantity -eq 2) ([string]$summary.Body.data.entitlements.kds_seat.quantity)

    # 6. Expired license: business 403, exportReadOnly survives.
    $expiredPayload = Copy-Map $basePayload
    $expiredPayload["licenseNo"] = "OFF04-EXPIRED-001"
    $expiredPayload["sequence"] = 4
    $expiredPayload["entitlements"] = @(
        [ordered]@{ code = "base.lifetime"; billingMode = "perpetual"; quantity = 1; validFrom = $now.AddDays(-30).ToString($fmt); validUntil = $now.AddHours(-1).ToString($fmt); status = "active" },
        [ordered]@{ code = "scan_order"; billingMode = "annual_subscription"; quantity = 1; validFrom = $now.AddDays(-30).ToString($fmt); validUntil = $now.AddHours(-1).ToString($fmt); status = "active" }
    )
    $r = Import-License "expired" $expiredPayload $manager
    Assert-True "expired-import" ([string]$r.Body.code -eq "200") ([string]$r.Body.message)
    $r = Invoke-Api "expired-business-owner" "Post" $businessRoute $owner @{}
    Assert-Api "expired-business-owner" $r 403 "E_LICENSE_EXPIRED"
    foreach ($role in @(@("owner", $owner), @("manager", $manager), @("admin", $admin))) {
        $r = Invoke-Api "expired-export-$($role[0])" "Post" $exportRoute $role[1] @{ range = "today" }
        Assert-Api "expired-export-$($role[0])" $r 200
    }
    $r = Invoke-Api "expired-export-staff" "Post" $exportRoute $staff @{ range = "today" }
    Assert-Api "expired-export-staff" $r 403 "E_EXPORT_ROLE"

    # Restore active license for the clock-anomaly phase.
    $restorePayload = Copy-Map $basePayload
    $restorePayload["licenseNo"] = "OFF04-RESTORE-001"
    $restorePayload["sequence"] = 5
    $r = Import-License "restore" $restorePayload $manager
    Assert-True "restore-import" ([string]$r.Body.code -eq "200") ([string]$r.Body.message)
    $r = Invoke-Api "restore-business-owner" "Post" $businessRoute $owner @{}
    Assert-Api "restore-business-owner" $r 200

    # 7. Clock anomaly (HMAC tamper) => 403; vendor clock-sync restores business.
    $statePath = Join-Path $LicenseDir "clock.state"
    $clockState = [IO.File]::ReadAllText($statePath, [Text.Encoding]::UTF8) | ConvertFrom-Json
    $clockState.anomalyCount = [int]$clockState.anomalyCount + 1
    Write-Utf8 $statePath (($clockState | ConvertTo-Json -Depth 10) + "`n")
    $r = Invoke-Api "clock-anomaly-business" "Post" $businessRoute $owner @{}
    Assert-Api "clock-anomaly-business" $r 403 "E_LICENSE_CLOCK_ANOMALY"
    $r = Invoke-Api "clock-anomaly-export-manager" "Post" $exportRoute $manager @{ range = "today" }
    Assert-Api "clock-anomaly-export-manager" $r 200
    $r = Invoke-Api "clock-anomaly-export-staff" "Post" $exportRoute $staff @{ range = "today" }
    Assert-Api "clock-anomaly-export-staff" $r 403 "E_EXPORT_ROLE"

    $syncPayload = [ordered]@{
        documentType = "clock-sync"; deploymentMode = "offline"; installationId = $InstallationId
        sequence = 1; nonce = [guid]::NewGuid().ToString("N"); trustedUtc = [DateTime]::UtcNow.ToString($fmt)
        issuedAt = [DateTime]::UtcNow.ToString($fmt)
    }
    $r = Import-License "clock-sync" $syncPayload $manager
    Assert-True "clock-sync-import" ([string]$r.Body.code -eq "200") ([string]$r.Body.message)
    $r = Invoke-Api "clock-sync-business" "Post" $businessRoute $owner @{}
    Assert-Api "clock-sync-business" $r 200
    $summary = Invoke-Api "summary-clock-sync" "Post" "tblgoods/license-summary" $manager @{}
    Assert-True "clock-sync-source" ([string]$summary.Body.data.clock.source -eq "clock-sync") ([string]$summary.Body.data.clock.source)

    # 7b. fingerprint_mismatch: exportReadOnly must reject (exact whitelist).
    Copy-Item $EnvFile $EnvFileBackup -Force
    Copy-Item $EnvFileB $EnvFile -Force
    $r = Invoke-Api "fp-mismatch-business" "Post" $businessRoute $owner @{}
    Assert-Api "fp-mismatch-business" $r 403 "E_LICENSE_FINGERPRINT_MISMATCH"
    $r = Invoke-Api "fp-mismatch-export-owner" "Post" $exportRoute $owner @{ range = "today" }
    Assert-Api "fp-mismatch-export-owner" $r 403 "E_LICENSE_FINGERPRINT_MISMATCH"
    $r = Invoke-Api "fp-mismatch-export-staff" "Post" $exportRoute $staff @{ range = "today" }
    Assert-Api "fp-mismatch-export-staff" $r 403 "E_EXPORT_ROLE"
    Copy-Item $EnvFileBackup $EnvFile -Force
    $r = Invoke-Api "fp-restored-export" "Post" $exportRoute $owner @{ range = "today" }
    Assert-Api "fp-restored-export" $r 200

    # 7c. suspended: business and exportReadOnly both rejected.
    $suspPayload = Copy-Map $basePayload
    $suspPayload["licenseNo"] = "OFF04-SUSPENDED-001"
    $suspPayload["sequence"] = 6
    $suspPayload["status"] = "suspended"
    $suspPayload["issuedAt"] = [DateTime]::UtcNow.ToString($fmt)
    $r = Import-License "suspended" $suspPayload $manager
    Assert-True "suspended-import" ([string]$r.Body.code -eq "200") ([string]$r.Body.message)
    $r = Invoke-Api "suspended-business" "Post" $businessRoute $owner @{}
    Assert-Api "suspended-business" $r 403 "E_LICENSE_SUSPENDED"
    foreach ($role in @(@("owner", $owner), @("manager", $manager), @("admin", $admin))) {
        $r = Invoke-Api "suspended-export-$($role[0])" "Post" $exportRoute $role[1] @{ range = "today" }
        Assert-Api "suspended-export-$($role[0])" $r 403 "E_LICENSE_SUSPENDED"
    }
    $r = Invoke-Api "suspended-export-staff" "Post" $exportRoute $staff @{ range = "today" }
    Assert-Api "suspended-export-staff" $r 403 "E_EXPORT_ROLE"
    $restore2Payload = Copy-Map $basePayload
    $restore2Payload["licenseNo"] = "OFF04-RESTORE2-001"
    $restore2Payload["sequence"] = 7
    $restore2Payload["issuedAt"] = [DateTime]::UtcNow.ToString($fmt)
    $r = Import-License "restore2" $restore2Payload $manager
    Assert-True "restore2-import" ([string]$r.Body.code -eq "200") ([string]$r.Body.message)
    $r = Invoke-Api "restore2-business" "Post" $businessRoute $owner @{}
    Assert-Api "restore2-business" $r 200

    # 8. Revocation: business 403, exportReadOnly survives.
    $revocationPayload = [ordered]@{
        documentType = "revocation"; deploymentMode = "offline"; installationId = $InstallationId
        sequence = 1; nonce = [guid]::NewGuid().ToString("N"); revokedAt = [DateTime]::UtcNow.ToString($fmt)
        licenses = @(
            "OFF04-TRIAL-001", "OFF04-BASE-001", "OFF04-ENT-001", "OFF04-EXPIRED-001",
            "OFF04-RESTORE-001", "OFF04-SUSPENDED-001", "OFF04-RESTORE2-001"
        )
    }
    $r = Import-License "revocation" $revocationPayload $manager
    Assert-True "revocation-import" ([string]$r.Body.code -eq "200") ([string]$r.Body.message)
    $r = Invoke-Api "revoked-business-owner" "Post" $businessRoute $owner @{}
    Assert-Api "revoked-business-owner" $r 403 "E_LICENSE_REVOKED"
    foreach ($role in @(@("owner", $owner), @("manager", $manager), @("admin", $admin))) {
        $r = Invoke-Api "revoked-export-$($role[0])" "Post" $exportRoute $role[1] @{ range = "today" }
        Assert-Api "revoked-export-$($role[0])" $r 200
    }
    $r = Invoke-Api "revoked-export-staff" "Post" $exportRoute $staff @{ range = "today" }
    Assert-Api "revoked-export-staff" $r 403 "E_EXPORT_ROLE"

    # 9. Exports are strictly read-only (counts unchanged).
    $countsBefore = @{
        orders = Mysql-Scalar "SELECT COUNT(*) FROM tbl_orders"
        products = Mysql-Scalar "SELECT COUNT(*) FROM tbl_products"
        prints = Mysql-Scalar "SELECT COUNT(*) FROM tbl_print_tasks"
    }
    $r = Invoke-Api "readonly-export-check" "Post" $exportRoute $owner @{ range = "today" }
    Assert-Api "readonly-export-check" $r 200
    $countsAfter = @{
        orders = Mysql-Scalar "SELECT COUNT(*) FROM tbl_orders"
        products = Mysql-Scalar "SELECT COUNT(*) FROM tbl_products"
        prints = Mysql-Scalar "SELECT COUNT(*) FROM tbl_print_tasks"
    }
    Assert-True "export-readonly-counts" (($countsBefore.orders -eq $countsAfter.orders) -and
        ($countsBefore.products -eq $countsAfter.products) -and ($countsBefore.prints -eq $countsAfter.prints))

    # 10. Summary after revocation.
    $summary = Invoke-Api "summary-revoked" "Post" "tblgoods/license-summary" $manager @{}
    Assert-True "revoked-status" ([string]$summary.Body.data.status -eq "revoked") ([string]$summary.Body.data.status)

    # 11. Inactive rows are an explicit off state, never "active with a missing
    # feature". The newest row has the current installation id + matching
    # fingerprint, so only the inactive flag can change the result.
    $inactivePayload = [ordered]@{
        licenseNo = "OFF04-INACTIVE-001"; deploymentMode = "offline"; installationId = $InstallationId
        customerName = "OFF-04 Inactive"; status = "inactive"; sequence = 90
        issuedAt = [DateTime]::UtcNow.ToString($fmt); catalogVersion = 1
        software = [ordered]@{ licenseType = "lifetime"; upgradeMode = "lifetime" }
        hardwareFingerprint = [ordered]@{ version = 1; algorithm = "sha256"; matchMin = 2; components = $components }
        entitlements = @(
            [ordered]@{ code = "base.lifetime"; billingMode = "perpetual"; quantity = 1; validFrom = $nowIso; validUntil = $null; status = "active" },
            [ordered]@{ code = "scan_order"; billingMode = "annual_subscription"; quantity = 1; validFrom = $nowIso; validUntil = $now.AddYears(1).ToString($fmt); status = "active" }
        )
    }
    $inactiveJson = ($inactivePayload | ConvertTo-Json -Depth 20 -Compress).Replace("'", "''")
    $licenseId = [int](Mysql-File ("INSERT INTO tbl_licenses(license_no,deployment_mode,shop_code,installation_id,customer_name,status,perpetual,software_upgrade_mode,valid_from,valid_until,grace_days,sequence,key_id,catalog_version,payload_json,payload_hash,signature,imported_at,created_at,updated_at) " +
        "VALUES('OFF04-INACTIVE-001','offline','$ShopCode','$InstallationId','OFF-04 Inactive','inactive',0,'lifetime','2026-01-01 00:00:00',NULL,0,90,'test-key',1,'$inactiveJson',REPEAT('a',64),'sig',NOW(),NOW(),NOW()); SELECT LAST_INSERT_ID();"))
    Assert-True "inactive-license-seeded" ($licenseId -gt 0) "licenseId=$licenseId"
    Mysql-File ("INSERT INTO tbl_license_entitlements(license_id,entitlement_code,billing_mode,quantity,valid_from,valid_until,status,source_sequence,created_at,updated_at) " +
        "VALUES($licenseId,'base.lifetime','perpetual',1,'2026-01-01 00:00:00',NULL,'active',90,NOW(),NOW())," +
        "($licenseId,'scan_order','annual_subscription',1,'2026-01-01 00:00:00',DATE_ADD(NOW(),INTERVAL 1 YEAR),'active',90,NOW(),NOW())") | Out-Null
    $r = Invoke-Api "inactive-license-business" "Post" $businessRoute $owner @{}
    Assert-Api "inactive-license-business" $r 403 "E_LICENSE_NOT_ACTIVATED"
    $r = Invoke-Api "inactive-license-export" "Post" $exportRoute $owner @{ range = "today" }
    Assert-Api "inactive-license-export" $r 403 "E_LICENSE_NOT_ACTIVATED"
    $r = Invoke-Api "inactive-license-summary" "Post" "tblgoods/license-summary" $manager @{}
    Assert-True "inactive-license-summary" ([string]$r.Body.data.status -eq "not_activated") ([string]$r.Body.data.status)

    # Same installation/fingerprint, active license, inactive base entitlement.
    Mysql-Scalar "UPDATE tbl_licenses SET status='active', sequence=91 WHERE id=$licenseId" | Out-Null
    Mysql-Scalar "UPDATE tbl_license_entitlements SET status='inactive', source_sequence=91 WHERE license_id=$licenseId AND entitlement_code='base.lifetime'" | Out-Null
    $r = Invoke-Api "inactive-entitlement-business" "Post" $businessRoute $owner @{}
    Assert-Api "inactive-entitlement-business" $r 403 "E_LICENSE_NOT_ACTIVATED"
    $r = Invoke-Api "inactive-entitlement-export" "Post" $exportRoute $owner @{ range = "today" }
    Assert-Api "inactive-entitlement-export" $r 403 "E_LICENSE_NOT_ACTIVATED"
    $r = Invoke-Api "inactive-entitlement-summary" "Post" "tblgoods/license-summary" $manager @{}
    Assert-True "inactive-entitlement-summary" ([string]$r.Body.data.status -eq "not_activated") ([string]$r.Body.data.status)

    # 12. Manual "backup now" through the normal manager-token API. The fake
    # script path is process env only; the request carries no path/script.
    $r = Invoke-Api "backup-now-manager" "Post" "tblgoods/backup-now" $manager @{}
    Assert-True "backup-now-manager" ([int]$r.Status -eq 200 -and [bool]$r.Body.data.queued) "status=$($r.Status) body=$($r.Body | ConvertTo-Json -Compress)"
    $reportFile = Join-Path $ProgramData "diagnostics/backup-report.json"
    $reportReady = $false
    for ($i = 0; $i -lt 50; $i++) {
        Start-Sleep -Milliseconds 200
        if (Test-Path -LiteralPath $reportFile) { $reportReady = $true; break }
    }
    Assert-True "backup-now-async-report" $reportReady "report not written: $reportFile"
    $r = Invoke-Api "backup-now-status" "Post" "tblgoods/backup-status" $manager @{}
    Assert-True "backup-now-status" ([int]$r.Status -eq 200 -and [bool]$r.Body.data.available -and
        [bool]$r.Body.data.report.ok -and [string]$r.Body.data.report.mode -eq "local-only") "status=$($r.Status) body=$($r.Body | ConvertTo-Json -Compress)"
    $r = Invoke-Api "backup-now-staff" "Post" "tblgoods/backup-now" $staff @{}
    Assert-Api "backup-now-staff" $r 403 "E_LICENSE_ADMIN_REQUIRED"
    $r = Invoke-Api "backup-now-no-token" "Post" "tblgoods/backup-now" "" @{}
    Assert-True "backup-now-no-token" ([int]$r.Status -eq 401) "status=$($r.Status) body=$($r.Text)"
    $r = Invoke-Api "backup-now-params" "Post" "tblgoods/backup-now" $manager @{ path = "C:\evil" }
    Assert-Api "backup-now-params" $r 400 "E_BACKUP_INVALID"
} finally {
    if ($server -and -not $server.HasExited) { Stop-Process -Id $server.Id -Force -ErrorAction SilentlyContinue }
    try {
        Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue |
            ForEach-Object { Stop-Process -Id $_.OwningProcess -Force -ErrorAction SilentlyContinue }
    } catch { }
}

$resultsJson = [string](ConvertTo-Json -InputObject ([object[]]$results.ToArray()) -Depth 12)
Write-Utf8 (Join-Path $OutDir "http-matrix-results.json") $resultsJson
$matrix = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    installationId = $InstallationId
    database = $DbName
    port = $Port
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
$matrixJson = [string](ConvertTo-Json -InputObject $matrix -Depth 12)
Write-Utf8 (Join-Path $OutDir "http-matrix.json") $matrixJson

if ($failures.Count -gt 0) {
    $failures | Set-Content (Join-Path $OutDir "failures.txt") -Encoding utf8
    Write-Error ("OFF-04 HTTP MATRIX FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-04_HTTP_MATRIX_PASS $OutDir"
