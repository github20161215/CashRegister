<#
.SYNOPSIS
OFF-06 restore matrix.

Uses a backup container produced by test-backup-container.ps1 -KeepData, then:
  * new-machine restore: business data restored, licenses inactive, clock/
    credentials cleared, HTTP license/business/export matrix;
  * same-machine restore: current revoked license/clock kept, credentials
    revoked, HTTP old token rejected and revoked-license export matrix;
  * old-schema backup rejected before any database change;
  * restore kill at decrypt/unpack/rollback-dump/db-import/uploads, recovery or
    no-journal temp cleanup;
  * no-journal restore temp cleanup.
#>
param(
    [string]$OutDir = "",
    [string]$BackupOutDir = "",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$MysqlExe = "",
    [string]$Stage = "",
    [string]$Fixture = "",
    [int]$HttpPort = 8098
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-06-2026-11-01/restore-matrix" }
if ($BackupOutDir -eq "") { $BackupOutDir = Join-Path $RepoRoot "work/offline-off-06-2026-11-01/backup-container" }
if ($Stage -eq "") { $Stage = Join-Path $RepoRoot "offline/staging" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $Stage "server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $Stage "server/php/php.ini" }
if ($MysqlExe -eq "") { $MysqlExe = Join-Path $Stage "server/mysql/bin/mysql.exe" }
if ($Fixture -eq "") { $Fixture = Join-Path $RepoRoot "tools/offline-license-fixture.php" }
$Schema = Join-Path $RepoRoot "offline/install-resources/db/schema.sql"
$MigrationsManifest = Join-Path $RepoRoot "offline/migrations-manifest.json"
$BackupScript = Join-Path $RepoRoot "offline/scripts/backup-instance.php"
$RestoreScript = Join-Path $RepoRoot "offline/scripts/restore-instance.php"
$BackupTest = Join-Path $RepoRoot "offline/scripts/test-backup-container.ps1"
$SourceRoot = Join-Path $BackupOutDir "programdata"
$SourceContainer = Join-Path $SourceRoot "backups/off06.lsfbak"
$PassFile = Join-Path $BackupOutDir "passphrase.txt"
$MysqlCnf = Join-Path $BackupOutDir "mysql-client.cnf"
$KeysDir = Join-Path $BackupOutDir "keys"

$failures = New-Object System.Collections.Generic.List[string]
$results = New-Object System.Collections.Generic.List[object]
$mysqlServers = New-Object System.Collections.Generic.List[object]

function Assert-True([string]$Name, [bool]$Condition, [string]$Detail = "") {
    $results.Add([pscustomobject]@{ name = $Name; pass = $Condition; detail = $Detail })
    if (-not $Condition) { $script:failures.Add("$Name $Detail") }
}
function Write-Utf8([string]$Path, [string]$Text) {
    $parent = Split-Path -Parent $Path
    if ($parent -and -not (Test-Path -LiteralPath $parent)) { New-Item -ItemType Directory -Force -Path $parent | Out-Null }
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}
function Read-Json([string]$Path) {
    return [IO.File]::ReadAllText($Path, [Text.Encoding]::UTF8) | ConvertFrom-Json
}
function Quote-Arg([string]$Value) {
    if ($Value -match '[\s;]') { return '"' + ($Value -replace '"', '\"') + '"' }
    return $Value
}
function Invoke-Process([string]$Exe, [string]$ArgumentLine) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $Exe; $psi.Arguments = $ArgumentLine; $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out; Stderr = $err; Text = ($out + $err) }
}
function Invoke-PhpScript([string]$ScriptPath, [string[]]$Arguments) {
    return Invoke-Process $PhpExe ("-c `"$PhpIni`" `"$ScriptPath`" " + ($Arguments -join " "))
}
function Invoke-Mysql([string[]]$Arguments) {
    $parts = @("--defaults-extra-file=$MysqlCnf") + $Arguments | ForEach-Object { Quote-Arg ([string]$_) }
    return Invoke-Process $MysqlExe ($parts -join " ")
}
function Invoke-Sql([string]$Sql) {
    return Invoke-Mysql @("-N", "-B", "-e", $Sql)
}
function Scalar([string]$Sql) {
    $r = Invoke-Sql $Sql
    if ($r.ExitCode -ne 0) { throw "SQL failed: $($r.Text)" }
    return (($r.Stdout -split "`r?`n")[0]).Trim()
}
function Import-MysqlFile([string]$Database, [string]$SqlFile) {
    $inner = "`"$MysqlExe`" --defaults-extra-file=$MysqlCnf --default-character-set=utf8mb4 $Database < `"$SqlFile`""
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = "cmd.exe"; $psi.Arguments = "/c `"$inner`""; $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out; Stderr = $err; Text = ($out + $err) }
}
function Seed-SchemaMigrations([string]$Database, [string[]]$Exclude = @()) {
    $manifest = Get-Content -LiteralPath $MigrationsManifest -Raw | ConvertFrom-Json
    $entries = @($manifest.schema) + @($manifest.migrations)
    $lines = New-Object System.Collections.Generic.List[string]
    for ($i = 0; $i -lt $entries.Count; $i++) {
        $entry = $entries[$i]
        if ($Exclude -contains [string]$entry.path) { continue }
        $kind = if ($i -eq 0) { "schema" } else { "migration" }
        $lines.Add("INSERT INTO schema_migrations(filename,sha256,size,kind) VALUES('$($entry.path)','$($entry.sha256)',$([int]$entry.size),'$kind');")
    }
    $file = Join-Path $OutDir ("schema-migrations-" + [guid]::NewGuid().ToString("N") + ".sql")
    Write-Utf8 $file (($lines -join "`n") + "`n")
    return Import-MysqlFile $Database $file
}
function New-TargetDb([string]$Name, [string[]]$MigrationsExclude = @()) {
    $r = Invoke-Sql "DROP DATABASE IF EXISTS $Name; CREATE DATABASE $Name CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
    if ($r.ExitCode -ne 0) { throw "cannot create $Name" }
    $r = Import-MysqlFile $Name $Schema
    if ($r.ExitCode -ne 0) { throw "cannot import schema $Name" }
    $r = Seed-SchemaMigrations $Name $MigrationsExclude
    if ($r.ExitCode -ne 0) { throw "cannot seed migrations $Name" }
    return $Name
}
function Rewrite-Dsn([string]$DataRootPath, [string]$Database) {
    $envPath = Join-Path $DataRootPath "config/offline.env"
    $text = [IO.File]::ReadAllText($envPath, [Text.Encoding]::UTF8)
    $dsn = "mysql:host=127.0.0.1;port=3306;dbname=$Database;charset=utf8mb4"
    $escaped = $dsn.Replace('\', '\\').Replace('"', '\"')
    $text = [regex]::Replace($text, '(?m)^DB_DSN=.*$', 'DB_DSN="' + $escaped + '"')
    Write-Utf8 $envPath $text
}
function Copy-Tree([string]$Source, [string]$Destination) {
    New-Item -ItemType Directory -Force -Path $Destination | Out-Null
    Copy-Item -Path (Join-Path $Source "*") -Destination $Destination -Recurse -Force
}
function New-DataRoot([string]$Root, [string]$Database, [string]$InstallationId, $Components) {
    New-Item -ItemType Directory -Force -Path (Join-Path $Root "config"), (Join-Path $Root "data/uploads/nested"), (Join-Path $Root "license"), (Join-Path $Root "backups"), (Join-Path $Root "diagnostics") | Out-Null
    $componentsFile = Join-Path $Root "components.json"
    Write-Utf8 $componentsFile (($Components | ConvertTo-Json -Compress) + "`n")
    $keys = Join-Path $Root "keys"
    $r = Invoke-PhpScript $Fixture @("keygen", "--out-dir=$keys")
    if ($r.ExitCode -ne 0) { throw "keygen: $($r.Text)" }
    $r = Invoke-PhpScript $Fixture @("clockkey", "--path=$(Join-Path $Root 'license/clock.key')")
    if ($r.ExitCode -ne 0) { throw "clockkey: $($r.Text)" }
    $r = Invoke-PhpScript $Fixture @("clockstate", "--path=$(Join-Path $Root 'license/clock.state')", "--key-path=$(Join-Path $Root 'license/clock.key')", "--installation-id=$InstallationId")
    if ($r.ExitCode -ne 0) { throw "clockstate: $($r.Text)" }
    $initial = Join-Path $Root "config/admin-initial-password.txt"
    Write-Utf8 $initial "InitPass123!`n"
    $r = Invoke-PhpScript $Fixture @(
        "env", "--out=$(Join-Path $Root 'config/offline.env')", "--installation-id=$InstallationId",
        "--components-file=$componentsFile", "--keys-file=$(Join-Path $keys 'public-keys.json')",
        "--key-file=$(Join-Path $Root 'license/clock.key')", "--state-file=$(Join-Path $Root 'license/clock.state')",
        "--data-dir=$(Join-Path $Root 'data')", "--license-dir=$(Join-Path $Root 'license')",
        "--db-dsn=mysql:host=127.0.0.1;port=3306;dbname=$Database;charset=utf8mb4",
        "--db-user=wsluser", "--db-pass=wsluser", "--initial-password-file=$initial"
    )
    if ($r.ExitCode -ne 0) { throw "env: $($r.Text)" }
    Write-Utf8 (Join-Path $Root "config/server.json") '{"url":"http://127.0.0.1:8081/","lanUrl":"http://192.168.50.10:8081/","httpPort":8081}'
    Write-Utf8 (Join-Path $Root "config/installation.json") (([ordered]@{
        schemaVersion = 1; installationId = $InstallationId; shopCode = "SH-OFF06"; productVersion = "2026.10.31.1"
        lanIp = "192.168.50.10"; lanUrl = "http://192.168.50.10:8081/"; httpPort = 8081
        hardwareFingerprint = [ordered]@{ version = 1; algorithm = "sha256"; matchMin = 2; components = $Components }
    } | ConvertTo-Json -Depth 8 -Compress) + "`n")
    Write-Utf8 (Join-Path $Root "data/uploads/current.txt") "current-upload"
    return $Root
}
function Start-TestServer([string]$DataRootPath, [string]$Database) {
    $env:LSF_OFFLINE_ENV = Join-Path $DataRootPath "config/offline.env"
    $env:DEPLOYMENT_MODE = "offline"
    $env:LICENSE_ENFORCEMENT = "1"
    $env:DB_DSN = "mysql:host=127.0.0.1;port=3306;dbname=$Database;charset=utf8mb4"
    $env:DB_USER = "wsluser"
    $env:DB_PASS = "wsluser"
    $out = Join-Path $OutDir ("http-" + [guid]::NewGuid().ToString("N") + ".out.log")
    $err = Join-Path $OutDir ("http-" + [guid]::NewGuid().ToString("N") + ".err.log")
    $p = Start-Process -FilePath $PhpExe -ArgumentList @("-c", $PhpIni, "-S", "127.0.0.1:$HttpPort", "-t", "web") `
        -WorkingDirectory (Join-Path $RepoRoot "backend-interface-yii2.0.55") -PassThru -WindowStyle Hidden `
        -RedirectStandardOutput $out -RedirectStandardError $err
    $script:mysqlServers.Add($p)
    for ($i = 0; $i -lt 40; $i++) {
        Start-Sleep -Milliseconds 250
        try {
            $r = Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:$HttpPort/index.php?r=tblgoods/ping" -TimeoutSec 2
            if ($r.StatusCode -eq 200) { return $p }
        } catch { }
    }
    throw "HTTP server did not start"
}
function Stop-TestServer($Process) {
    if ($Process -and -not $Process.HasExited) { Stop-Process -Id $Process.Id -Force -ErrorAction SilentlyContinue }
    try {
        Get-NetTCPConnection -LocalPort $HttpPort -State Listen -ErrorAction SilentlyContinue |
            ForEach-Object { Stop-Process -Id $_.OwningProcess -Force -ErrorAction SilentlyContinue }
    } catch { }
}
function Invoke-Api([string]$Name, [string]$Route, [string]$Token, $Body, [hashtable]$Headers = @{}) {
    Add-Type -AssemblyName System.Net.Http | Out-Null
    $client = [System.Net.Http.HttpClient]::new()
    $url = "http://127.0.0.1:$HttpPort/index.php?r=$Route"
    $request = [System.Net.Http.HttpRequestMessage]::new([System.Net.Http.HttpMethod]::Post, $url)
    foreach ($key in $Headers.Keys) { $request.Headers.TryAddWithoutValidation([string]$key, [string]$Headers[$key]) | Out-Null }
    if ($Token) { $request.Headers.Authorization = [System.Net.Http.Headers.AuthenticationHeaderValue]::new("Bearer", $Token) }
    $json = if ($Body -is [string]) { $Body } else { $Body | ConvertTo-Json -Depth 20 -Compress }
    $request.Content = [System.Net.Http.StringContent]::new($json, [Text.Encoding]::UTF8, "application/json")
    try {
        $response = $client.SendAsync($request).GetAwaiter().GetResult()
        $status = [int]$response.StatusCode
        $text = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
    } catch { $status = 0; $text = $_.Exception.Message }
    finally { $client.Dispose(); $request.Dispose() }
    $obj = $null; try { $obj = $text | ConvertFrom-Json } catch { }
    Write-Utf8 (Join-Path $OutDir ("api-$Name.json")) ("HTTP $status`n$text")
    return [pscustomobject]@{ Status = $status; Body = $obj; Text = $text }
}

foreach ($required in @($PhpExe, $PhpIni, $MysqlExe, $Fixture, $Schema, $MigrationsManifest, $BackupScript, $RestoreScript)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
if (Get-NetTCPConnection -LocalPort $HttpPort -State Listen -ErrorAction SilentlyContinue) { throw "HTTP test port $HttpPort is in use" }
if (Test-Path -LiteralPath $OutDir) {
    $meSid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    Get-ChildItem -LiteralPath $OutDir -Recurse -Force -File -ErrorAction SilentlyContinue |
        ForEach-Object { & icacls.exe $_.FullName /grant "*${meSid}:F" /Q 2>$null | Out-Null }
    & icacls.exe $OutDir /grant "*${meSid}:(OI)(CI)F" /T /C /Q 2>$null | Out-Null
    Remove-Item -LiteralPath $OutDir -Recurse -Force
}
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

# Produce/refresh the source backup and keep its plaintext test root.
$prep = Invoke-Process "powershell.exe" "-NoProfile -ExecutionPolicy Bypass -File `"$BackupTest`" -KeepData -OutDir `"$BackupOutDir`""
if ($prep.ExitCode -ne 0) { throw "backup test preparation failed: $($prep.Text)" }
if (-not (Test-Path -LiteralPath $SourceContainer)) { throw "source backup container missing" }
$sourceInstall = Read-Json (Join-Path $SourceRoot "config/installation.json")
$sourceId = [string]$sourceInstall.installationId
$sourceComponents = $sourceInstall.hardwareFingerprint.components

try {
    # ---------- new machine ----------
    $NewDb = "cashreg_off06_new_" + ([guid]::NewGuid().ToString("N").Substring(0, 8))
    $NewRoot = Join-Path $OutDir "newroot"
    $newId = "LSF-OFF06-NEW-" + ([guid]::NewGuid().ToString("N").Substring(0, 6).ToUpperInvariant())
    $newComponents = [ordered]@{
        machineGuid = ("1" * 64); systemVolume = ("2" * 64); baseboardUuid = ("3" * 64)
    }
    New-DataRoot $NewRoot $NewDb $newId $newComponents | Out-Null
    New-TargetDb $NewDb | Out-Null

    # Service gate: online services are rejected before any DB/file change;
    # installed-but-stopped services require the wrapper's maintenance token.
    $savedRestoreTest = [Environment]::GetEnvironmentVariable("LSF_RESTORE_TEST", "Process")
    $savedServiceState = [Environment]::GetEnvironmentVariable("LSF_RESTORE_TEST_SERVICE_STATE", "Process")
    try {
        $env:LSF_RESTORE_TEST = "1"
        $env:LSF_RESTORE_TEST_SERVICE_STATE = "running"
        $onlineRestore = Invoke-PhpScript $RestoreScript @(
            "--install-root=$Stage", "--data-root=$NewRoot", "--container=$SourceContainer",
            "--recovery-passphrase-file=$PassFile", "--target-db=$NewDb", "--mode=auto", "--test-mode", "--json"
        )
        Assert-True "services-online-restore-rejected" ($onlineRestore.ExitCode -eq 2 -and
            $onlineRestore.Text -match "not fully stopped") "exit=$($onlineRestore.ExitCode) out=$($onlineRestore.Text)"
        Assert-True "services-online-no-journal" (-not (Test-Path -LiteralPath (Join-Path $NewRoot "backups/restore.journal.json"))) "journal created"

        $env:LSF_RESTORE_TEST_SERVICE_STATE = "stopped"
        $noTokenRestore = Invoke-PhpScript $RestoreScript @(
            "--install-root=$Stage", "--data-root=$NewRoot", "--container=$SourceContainer",
            "--recovery-passphrase-file=$PassFile", "--target-db=$NewDb", "--mode=auto", "--test-mode", "--json"
        )
        Assert-True "services-stopped-need-token" ($noTokenRestore.ExitCode -eq 2 -and
            $noTokenRestore.Text -match "maintenance token is required") "exit=$($noTokenRestore.ExitCode) out=$($noTokenRestore.Text)"
        Assert-True "services-stopped-no-journal" (-not (Test-Path -LiteralPath (Join-Path $NewRoot "backups/restore.journal.json"))) "journal created"

        foreach ($badState in @("StartPending", "Paused", "Unknown")) {
            $badMap = [ordered]@{
                LishoufuWeb = $badState; LishoufuPHP = "Stopped"
                LishoufuPrintWorker = "Stopped"; LishoufuSvc = "Stopped"
            }
            $env:LSF_RESTORE_TEST_SERVICE_STATE = ($badMap | ConvertTo-Json -Compress)
            $badGate = Invoke-PhpScript $RestoreScript @(
                "--install-root=$Stage", "--data-root=$NewRoot", "--recover-only", "--test-mode", "--json"
            )
            Assert-True "service-state-$badState-rejected" ($badGate.ExitCode -eq 2 -and
                $badGate.Text -match "only Stopped/Missing are allowed") "exit=$($badGate.ExitCode) out=$($badGate.Text)"
            Assert-True "service-state-$badState-no-journal" (-not (Test-Path -LiteralPath (Join-Path $NewRoot "backups/restore.journal.json"))) "journal created"
        }
        $env:LSF_RESTORE_TEST_SERVICE_STATE = "stopped"

        $gateToken = "restore-gate-" + [guid]::NewGuid().ToString("N")
        $gateFlag = [ordered]@{
            version = 1; token = $gateToken; servicesStopped = $true
            servicesBefore = [ordered]@{ LishoufuWeb = "Stopped"; LishoufuPHP = "Stopped"; LishoufuPrintWorker = "Stopped"; LishoufuSvc = "Stopped" }
            servicesAfterStop = [ordered]@{ LishoufuWeb = "Stopped"; LishoufuPHP = "Stopped"; LishoufuPrintWorker = "Stopped"; LishoufuSvc = "Stopped" }
        }
        $gateFlagPath = Join-Path $NewRoot "backups/maintenance.flag"
        Write-Utf8 $gateFlagPath (($gateFlag | ConvertTo-Json -Depth 6 -Compress) + "`n")
        try {
            $gateOk = Invoke-PhpScript $RestoreScript @(
                "--install-root=$Stage", "--data-root=$NewRoot", "--recover-only",
                "--maintenance-token=$gateToken", "--test-mode", "--json"
            )
            Assert-True "services-stopped-wrapper-token-accepted" ($gateOk.ExitCode -eq 0 -and
                $gateOk.Text -match '"recovered": false') "exit=$($gateOk.ExitCode) out=$($gateOk.Text)"
        } finally {
            Remove-Item -LiteralPath $gateFlagPath -Force -ErrorAction SilentlyContinue
        }
    } finally {
        if ($null -eq $savedRestoreTest) { Remove-Item Env:LSF_RESTORE_TEST -ErrorAction SilentlyContinue } else { $env:LSF_RESTORE_TEST = $savedRestoreTest }
        if ($null -eq $savedServiceState) { Remove-Item Env:LSF_RESTORE_TEST_SERVICE_STATE -ErrorAction SilentlyContinue } else { $env:LSF_RESTORE_TEST_SERVICE_STATE = $savedServiceState }
    }

    Invoke-Sql "INSERT INTO $NewDb.tbl_shop_settings(shop_code,skey,svalue,updated_at) VALUES('SH-OFF06','current_marker','1',NOW())" | Out-Null

    $newRestore = Invoke-PhpScript $RestoreScript @(
        "--install-root=$Stage", "--data-root=$NewRoot", "--container=$SourceContainer",
        "--recovery-passphrase-file=$PassFile", "--target-db=$NewDb", "--mode=auto", "--test-mode", "--json"
    )
    Write-Utf8 (Join-Path $OutDir "new-restore.out.txt") $newRestore.Text
    Assert-True "new-restore-exit" ($newRestore.ExitCode -eq 0) "exit=$($newRestore.ExitCode) out=$($newRestore.Text)"
    $newJson = $null; try { $newJson = $newRestore.Stdout | ConvertFrom-Json } catch { }
    Assert-True "new-mode" ($null -ne $newJson -and [string]$newJson.mode -eq "new") "mode=$($newJson.mode)"
    Assert-True "new-config-retained" ([string](Read-Json (Join-Path $NewRoot "config/installation.json")).installationId -eq $newId) "installation id changed"
    Assert-True "new-business-restored" ((Scalar "SELECT COUNT(*) FROM $NewDb.tbl_sys_shop_info") -eq "1" -and
        (Scalar "SELECT COUNT(*) FROM $NewDb.tbl_tables") -eq "3" -and
        (Scalar "SELECT COUNT(*) FROM $NewDb.tbl_shop_settings WHERE skey='backup_marker'") -eq "1") "business rows missing"
    Assert-True "new-current-marker-gone" ((Scalar "SELECT COUNT(*) FROM $NewDb.tbl_shop_settings WHERE skey='current_marker'") -eq "0") "current marker survived"
    Assert-True "new-license-inactive" ((Scalar "SELECT status FROM $NewDb.tbl_licenses WHERE license_no='BACKUP-ACTIVE-001'") -eq "inactive") "license not inactive"
    Assert-True "new-entitlement-inactive" ((Scalar "SELECT status FROM $NewDb.tbl_license_entitlements LIMIT 1") -eq "inactive") "entitlement not inactive"
    Assert-True "new-clock-cleared" ((Scalar "SELECT COUNT(*) FROM $NewDb.tbl_license_clock") -eq "0") "clock rows remain"
    Assert-True "new-credentials-cleared" ((Scalar "SELECT COUNT(*) FROM $NewDb.tbl_device_binds") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $NewDb.tbl_cashiers WHERE token<>''") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $NewDb.tbl_kds_devices WHERE login_token<>''") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $NewDb.tbl_h5_sessions") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $NewDb.tbl_order_keys") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $NewDb.tbl_table_qr_tokens") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $NewDb.tbl_print_agent_heartbeat") -eq "0") "credentials not cleared"

    # HTTP matrix on the new machine after restore.
    Invoke-Sql "UPDATE $NewDb.tbl_cashiers SET token='new-owner-token', token_expires_at=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE employee_no='OWNER'" | Out-Null
    Invoke-Sql "UPDATE $NewDb.tbl_cashiers SET token='new-staff-token', token_expires_at=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE employee_no='STAFF'" | Out-Null
    $server = Start-TestServer $NewRoot $NewDb
    try {
        $old = Invoke-Api "new-old-owner" "tblgoods/boss-dashboard" "off04-owner-token" @{}
        Assert-True "new-old-token-invalid" ($old.Body.code -eq 401 -or $old.Body.code -eq 403) "status=$($old.Status) code=$($old.Body.code)"
        $oldKds = Invoke-Api "new-old-kds" "tblgoods/kds-poll" "" @{} @{ "X-Kds-Token" = "off04-kds-token"; "X-Machine-Code" = "OFF06-KDS" }
        Assert-True "new-old-kds-invalid" ($oldKds.Status -eq 401 -or $oldKds.Status -eq 403 -or $oldKds.Body.code -eq 401 -or $oldKds.Body.code -eq 403) "status=$($oldKds.Status) body=$($oldKds.Text)"
        $biz = Invoke-Api "new-business" "tblgoods/boss-dashboard" "new-owner-token" @{}
        Assert-True "new-business-403" ($biz.Status -eq 403) "status=$($biz.Status) body=$($biz.Text)"
        $exp = Invoke-Api "new-export" "tblgoods/reportexport" "new-owner-token" @{ range = "today" }
        Assert-True "new-export-403" ($exp.Status -eq 403) "status=$($exp.Status)"
        $staffExp = Invoke-Api "new-export-staff" "tblgoods/reportexport" "new-staff-token" @{ range = "today" }
        Assert-True "new-export-staff-403" ($staffExp.Status -eq 403) "status=$($staffExp.Status)"
        $summary = Invoke-Api "new-summary" "tblgoods/license-summary" "new-owner-token" @{}
        Assert-True "new-summary-not-active" ($summary.Status -eq 200 -and [string]$summary.Body.data.status -ne "active") "status=$($summary.Status) body=$($summary.Text)"
        Assert-True "new-clock-summary" ($summary.Status -eq 200 -and $null -ne $summary.Body.data.effectiveNow) "effectiveNow missing"
    } finally { Stop-TestServer $server }

    # ---------- vendor recovery material restore ----------
    $VendorContainer = Join-Path $BackupOutDir "programdata/backups/vendor-only.lsfbak"
    $VendorPrivate = Join-Path $BackupOutDir "vendor/x25519-private.txt"
    $VendorWrongPrivate = Join-Path $BackupOutDir "vendor2/x25519-private.txt"
    $VendorPublicKeys = Join-Path $KeysDir "public-keys.json"
    if (Test-Path -LiteralPath $VendorContainer) {
        $VendorDb = New-TargetDb ("cashreg_off06_vendor_" + [guid]::NewGuid().ToString("N").Substring(0, 8))
        $vendorRestore = Invoke-PhpScript $RestoreScript @(
            "--install-root=$Stage", "--data-root=$NewRoot", "--container=$VendorContainer",
            "--vendor-recovery-private-key-file=$VendorPrivate", "--vendor-public-keys-file=$VendorPublicKeys",
            "--target-db=$VendorDb", "--mode=new", "--test-mode", "--json"
        )
        Write-Utf8 (Join-Path $OutDir "vendor-restore.out.txt") $vendorRestore.Text
        Assert-True "vendor-restore" ($vendorRestore.ExitCode -eq 0 -and $vendorRestore.Stdout -match '"recipientType": "vendor-x25519"') "exit=$($vendorRestore.ExitCode) out=$($vendorRestore.Text)"
        Assert-True "vendor-restore-business" ((Scalar "SELECT COUNT(*) FROM $VendorDb.tbl_tables") -eq "3" -and
            (Scalar "SELECT status FROM $VendorDb.tbl_licenses WHERE license_no='BACKUP-ACTIVE-001'") -eq "inactive") "business/license not restored/isolated"
        $VendorWrongDb = New-TargetDb ("cashreg_off06_vendorwrong_" + [guid]::NewGuid().ToString("N").Substring(0, 8))
        Invoke-Sql "INSERT INTO $VendorWrongDb.tbl_shop_settings(shop_code,skey,svalue,updated_at) VALUES('SH-OFF06','vendor_wrong_marker','1',NOW())" | Out-Null
        $vendorWrongRestore = Invoke-PhpScript $RestoreScript @(
            "--install-root=$Stage", "--data-root=$NewRoot", "--container=$VendorContainer",
            "--vendor-recovery-private-key-file=$VendorWrongPrivate", "--vendor-public-keys-file=$VendorPublicKeys",
            "--target-db=$VendorWrongDb", "--mode=new", "--test-mode", "--json"
        )
        Write-Utf8 (Join-Path $OutDir "vendor-wrong-restore.out.txt") $vendorWrongRestore.Text
        Assert-True "vendor-wrong-restore-fails" ($vendorWrongRestore.ExitCode -eq 2 -and $vendorWrongRestore.Text -match "vendor recovery key is incorrect") "exit=$($vendorWrongRestore.ExitCode) out=$($vendorWrongRestore.Text)"
        Assert-True "vendor-wrong-target-unchanged" ((Scalar "SELECT COUNT(*) FROM $VendorWrongDb.tbl_shop_settings WHERE skey='vendor_wrong_marker'") -eq "1") "target changed"
    } else {
        Assert-True "vendor-container-present" $false "vendor-only.lsfbak missing"
    }

    # ---------- same machine ----------
    $SameDb = "cashreg_off06_same_" + ([guid]::NewGuid().ToString("N").Substring(0, 8))
    $SameRoot = Join-Path $OutDir "sameroot"
    New-Item -ItemType Directory -Force -Path (Join-Path $SameRoot "config"), (Join-Path $SameRoot "license"), (Join-Path $SameRoot "backups"), (Join-Path $SameRoot "data/uploads") | Out-Null
    Copy-Item (Join-Path $SourceRoot "config/*") (Join-Path $SameRoot "config") -Force -Recurse
    Copy-Item (Join-Path $SourceRoot "license/*") (Join-Path $SameRoot "license") -Force -Recurse
    Rewrite-Dsn $SameRoot $SameDb
    New-TargetDb $SameDb | Out-Null
    $fpPayload = ('{"hardwareFingerprint":' + ([ordered]@{version=1;algorithm="sha256";matchMin=2;components=$sourceComponents} | ConvertTo-Json -Compress) + '}')
$sameSeed = @"
INSERT INTO tbl_shop_settings(shop_code,skey,svalue,updated_at) VALUES('SH-OFF06','current_marker','1',NOW());
INSERT INTO tbl_licenses(license_no,deployment_mode,shop_code,installation_id,customer_name,status,perpetual,software_upgrade_mode,valid_from,valid_until,grace_days,sequence,key_id,catalog_version,payload_json,payload_hash,signature,imported_at,created_at,updated_at)
VALUES('CURRENT-REVOKED-001','offline','SH-OFF06','$sourceId','Current','active',0,'lifetime','2026-01-01 00:00:00','2027-01-01 00:00:00',0,99,'test-key','1','$fpPayload',REPEAT('a',64),'sig',NOW(),NOW(),NOW());
INSERT INTO tbl_license_clock(installation_id,last_trusted_utc,max_seen_utc,anomaly_count,last_source,state_hash,updated_at)
VALUES('$sourceId','2030-01-01 00:00:00','2030-01-01 00:00:00',7,'test','',NOW());
INSERT INTO tbl_license_revocations(scope_key,deployment_mode,shop_code,installation_id,license_no,sequence,revoked_at,nonce_hash,key_id,payload_json,payload_hash,signature,imported_at,created_at)
VALUES('offline:SH-OFF06:$sourceId','offline','SH-OFF06','$sourceId','CURRENT-REVOKED-001',99,NOW(),REPEAT('b',64),'test-key','{}',REPEAT('c',64),'sig',NOW(),NOW());
"@
    $sameSeedFile = Join-Path $OutDir "same-seed.sql"; Write-Utf8 $sameSeedFile $sameSeed
    $r = Import-MysqlFile $SameDb $sameSeedFile; if ($r.ExitCode -ne 0) { throw "same seed: $($r.Text)" }

    $sameRestore = Invoke-PhpScript $RestoreScript @(
        "--install-root=$Stage", "--data-root=$SameRoot", "--container=$SourceContainer",
        "--recovery-passphrase-file=$PassFile", "--target-db=$SameDb", "--mode=auto", "--test-mode", "--json"
    )
    Write-Utf8 (Join-Path $OutDir "same-restore.out.txt") $sameRestore.Text
    Assert-True "same-restore-exit" ($sameRestore.ExitCode -eq 0) "exit=$($sameRestore.ExitCode) out=$($sameRestore.Text)"
    $sameJson = $null; try { $sameJson = $sameRestore.Stdout | ConvertFrom-Json } catch { }
    Assert-True "same-mode" ($null -ne $sameJson -and [string]$sameJson.mode -eq "same") "mode=$($sameJson.mode)"
    Assert-True "same-license-current-preserved" ((Scalar "SELECT status FROM $SameDb.tbl_licenses WHERE license_no='CURRENT-REVOKED-001'") -eq "active") "license row changed"
    Assert-True "same-revocation-preserved" ((Scalar "SELECT COUNT(*) FROM $SameDb.tbl_license_revocations") -ge "1") "revocation lost"
    Assert-True "same-backup-license-not-resurrected" ((Scalar "SELECT COUNT(*) FROM $SameDb.tbl_licenses WHERE license_no='BACKUP-ACTIVE-001'") -eq "0") "backup license row present"
    Assert-True "same-business-restored" ((Scalar "SELECT COUNT(*) FROM $SameDb.tbl_shop_settings WHERE skey='backup_marker'") -eq "1" -and
        (Scalar "SELECT COUNT(*) FROM $SameDb.tbl_shop_settings WHERE skey='current_marker'") -eq "0") "business not restored"
    Assert-True "same-clock-max" ((Scalar "SELECT last_trusted_utc FROM $SameDb.tbl_license_clock WHERE installation_id='$sourceId'") -like "2030-01-01*") "clock regressed"
    Assert-True "same-clock-anomaly" ((Scalar "SELECT anomaly_count FROM $SameDb.tbl_license_clock WHERE installation_id='$sourceId'") -eq "7") "anomaly count lost"
    $state = Read-Json (Join-Path $SameRoot "license/clock.state")
    Assert-True "same-clock-state" ([string]$state.installationId -eq $sourceId -and $state.lastTrustedUtc -like "2030-01-01*" -and $null -ne $state.hmac) "clock.state invalid"
    Assert-True "same-credentials-cleared" ((Scalar "SELECT COUNT(*) FROM $SameDb.tbl_device_binds") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $SameDb.tbl_cashiers WHERE token<>''") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $SameDb.tbl_kds_devices WHERE login_token<>''") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $SameDb.tbl_h5_sessions") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $SameDb.tbl_order_keys") -eq "0" -and
        (Scalar "SELECT COUNT(*) FROM $SameDb.tbl_table_qr_tokens") -eq "0") "same credentials not cleared"
    Assert-True "same-old-device-binds-cleared" ((Scalar "SELECT COUNT(*) FROM $SameDb.tbl_device_binds") -eq "0") "device binds remain"
    Assert-True "same-old-h5-sessions-cleared" ((Scalar "SELECT COUNT(*) FROM $SameDb.tbl_h5_sessions") -eq "0") "H5 sessions remain"
    Assert-True "same-old-order-keys-cleared" ((Scalar "SELECT COUNT(*) FROM $SameDb.tbl_order_keys") -eq "0") "order keys remain"
    Assert-True "same-old-qr-tokens-cleared" ((Scalar "SELECT COUNT(*) FROM $SameDb.tbl_table_qr_tokens") -eq "0") "table QR tokens remain"

    Invoke-Sql "UPDATE $SameDb.tbl_cashiers SET token='same-owner-token', token_expires_at=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE employee_no='OWNER'" | Out-Null
    Invoke-Sql "UPDATE $SameDb.tbl_cashiers SET token='same-staff-token', token_expires_at=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE employee_no='STAFF'" | Out-Null
    $server = Start-TestServer $SameRoot $SameDb
    try {
        $old = Invoke-Api "same-old-owner" "tblgoods/boss-dashboard" "off04-owner-token" @{}
        Assert-True "same-old-token-invalid" ($old.Body.code -eq 401 -or $old.Body.code -eq 403) "status=$($old.Status) code=$($old.Body.code)"
        $oldKds = Invoke-Api "same-old-kds" "tblgoods/kds-poll" "" @{} @{ "X-Kds-Token" = "off04-kds-token"; "X-Machine-Code" = "OFF06-KDS" }
        Assert-True "same-old-kds-invalid" ($oldKds.Status -eq 401 -or $oldKds.Status -eq 403 -or $oldKds.Body.code -eq 401 -or $oldKds.Body.code -eq 403) "status=$($oldKds.Status) body=$($oldKds.Text)"
        $biz = Invoke-Api "same-business" "tblgoods/boss-dashboard" "same-owner-token" @{}
        Assert-True "same-business-clock-403" ($biz.Status -eq 403 -and [string]$biz.Body.errorCode -eq "E_LICENSE_CLOCK_ANOMALY") "status=$($biz.Status) body=$($biz.Text)"
        $exp = Invoke-Api "same-export" "tblgoods/reportexport" "same-owner-token" @{ range = "today" }
        Assert-True "same-export-200" ($exp.Status -eq 200) "status=$($exp.Status) body=$($exp.Text)"
        $staffExp = Invoke-Api "same-export-staff" "tblgoods/reportexport" "same-staff-token" @{ range = "today" }
        Assert-True "same-export-staff-403" ($staffExp.Status -eq 403) "status=$($staffExp.Status)"
        $summary = Invoke-Api "same-summary" "tblgoods/license-summary" "same-owner-token" @{}
        Assert-True "same-summary-clock-anomaly" ($summary.Status -eq 200 -and [string]$summary.Body.data.status -eq "clock_anomaly") "status=$($summary.Status) body=$($summary.Text)"
        Assert-True "same-effective-now-2030" ([string]$summary.Body.data.effectiveNow -like "2030-01-01*") "effectiveNow=$($summary.Body.data.effectiveNow)"
    } finally { Stop-TestServer $server }

    # ---------- old schema rejection ----------
    $OldDb = "cashreg_off06_old_" + ([guid]::NewGuid().ToString("N").Substring(0, 8))
    $OldRoot = Join-Path $OutDir "oldroot"
    New-DataRoot $OldRoot $OldDb $sourceId $sourceComponents | Out-Null
    $exclude = @("20261031_04_license_clock_sync.sql")
    New-TargetDb $OldDb $exclude | Out-Null
    Copy-Item (Join-Path $SourceRoot "data/uploads/*") (Join-Path $OldRoot "data/uploads") -Recurse -Force
    $oldContainer = Join-Path $OutDir "old-schema.lsfbak"
    $oldBackup = Invoke-PhpScript $BackupScript @(
        "--install-root=$Stage", "--data-root=$OldRoot", "--out=$oldContainer",
        "--recovery-passphrase-file=$PassFile", "--json"
    )
    Assert-True "old-schema-backup" ($oldBackup.ExitCode -eq 0) "exit=$($oldBackup.ExitCode) out=$($oldBackup.Text)"
    $OldTarget = New-TargetDb ("cashreg_off06_oldtarget_" + [guid]::NewGuid().ToString("N").Substring(0, 8))
    Invoke-Sql "INSERT INTO $OldTarget.tbl_shop_settings(shop_code,skey,svalue,updated_at) VALUES('SH-OFF06','old_target_marker','1',NOW())" | Out-Null
    $oldRestore = Invoke-PhpScript $RestoreScript @(
        "--install-root=$Stage", "--data-root=$OldRoot", "--container=$oldContainer",
        "--recovery-passphrase-file=$PassFile", "--target-db=$OldTarget", "--mode=new", "--test-mode", "--json"
    )
    Write-Utf8 (Join-Path $OutDir "old-schema-restore.out.txt") $oldRestore.Text
    Assert-True "old-schema-rejected" ($oldRestore.ExitCode -eq 2 -and $oldRestore.Text -match "schema is (older|incompatible)|migration count") "exit=$($oldRestore.ExitCode) out=$($oldRestore.Text)"
    Assert-True "old-schema-target-unchanged" ((Scalar "SELECT COUNT(*) FROM $OldTarget.tbl_shop_settings WHERE skey='old_target_marker'") -eq "1") "target changed"
    Assert-True "old-schema-no-journal" (-not (Test-Path -LiteralPath (Join-Path $OldRoot "backups/restore.journal.json"))) "journal created"

    # ---------- restore kill stages ----------
    $killRoot = Join-Path $OutDir "killroot"
    New-DataRoot $killRoot ("cashreg_off06_killseed_" + [guid]::NewGuid().ToString("N").Substring(0, 8)) $newId $newComponents | Out-Null
    $env:LSF_RESTORE_TEST = "1"
    try {
    foreach ($killStage in @("decrypt", "unpack", "rollback-dump", "db-import", "uploads")) {
        $killDb = New-TargetDb ("cashreg_off06_kill_" + $killStage.Replace('-', '_') + "_" + [guid]::NewGuid().ToString("N").Substring(0, 6))
        Invoke-Sql "INSERT INTO $killDb.tbl_shop_settings(shop_code,skey,svalue,updated_at) VALUES('SH-OFF06','kill_marker','1',NOW())" | Out-Null
        Rewrite-Dsn $killRoot $killDb
        Write-Utf8 (Join-Path $killRoot "data/uploads/kill.txt") "kill-current-upload"
        $killed = Invoke-PhpScript $RestoreScript @(
            "--install-root=$Stage", "--data-root=$killRoot", "--container=$SourceContainer",
            "--recovery-passphrase-file=$PassFile", "--target-db=$killDb", "--mode=new", "--test-mode",
            "--test-kill-after=$killStage", "--json"
        )
        Write-Utf8 (Join-Path $OutDir "kill-$killStage.out.txt") $killed.Text
        Assert-True "kill-$killStage-exit" ($killed.ExitCode -eq 137) "exit=$($killed.ExitCode) out=$($killed.Text)"
        $journal = Join-Path $killRoot "backups/restore.journal.json"
        if ($killStage -in @("db-import", "uploads")) {
            Assert-True "kill-$killStage-journal" (Test-Path -LiteralPath $journal) "journal missing"
            $recover = Invoke-PhpScript $RestoreScript @(
                "--install-root=$Stage", "--data-root=$killRoot", "--recover-only", "--test-mode", "--json"
            )
            Assert-True "kill-$killStage-recovered" ($recover.ExitCode -eq 0 -and $recover.Stdout -match '"recovered": true') "exit=$($recover.ExitCode) out=$($recover.Text)"
        } else {
            $recover = Invoke-PhpScript $RestoreScript @(
                "--install-root=$Stage", "--data-root=$killRoot", "--recover-only", "--test-mode", "--json"
            )
            Assert-True "kill-$killStage-cleanup" ($recover.ExitCode -eq 0) "exit=$($recover.ExitCode) out=$($recover.Text)"
        }
        Assert-True "kill-$killStage-db-unchanged" ((Scalar "SELECT COUNT(*) FROM $killDb.tbl_shop_settings WHERE skey='kill_marker'") -eq "1") "db changed"
        $killUpload = [string](Get-Content -LiteralPath (Join-Path $killRoot "data/uploads/kill.txt") -Raw -ErrorAction SilentlyContinue)
        Assert-True "kill-$killStage-upload-unchanged" ($killUpload -match "kill-current-upload") "upload changed"
        $left = @(Get-ChildItem -LiteralPath (Join-Path $killRoot "backups") -Force | Where-Object {
            $_.Name -like ".restore*" -or $_.Name -eq "restore.journal.json"
        }).Count
        Assert-True "kill-$killStage-temp-clean" ($left -eq 0) "left=$left"
    }
    } finally { Remove-Item Env:LSF_RESTORE_TEST -ErrorAction SilentlyContinue }

    # ---------- no-journal restore temp cleanup ----------
    $staleRoot = Join-Path $OutDir "staleroot"
    New-DataRoot $staleRoot ("cashreg_off06_stale_" + [guid]::NewGuid().ToString("N").Substring(0, 8)) $newId $newComponents | Out-Null
    $staleBackups = Join-Path $staleRoot "backups"
    New-Item -ItemType Directory -Force -Path (Join-Path $staleBackups ".restore-stage-stale"), (Join-Path $staleBackups ".restore-stale") | Out-Null
    Write-Utf8 (Join-Path $staleBackups ".restore-stage-stale/secret.txt") "STALE-SECRET"
    Write-Utf8 (Join-Path $staleBackups ".restore-stale/secret.txt") "STALE-SECRET"
    Write-Utf8 (Join-Path $staleBackups ".restore-stale.tar") "STALE-SECRET"
    $cleanup = Invoke-PhpScript $RestoreScript @(
        "--install-root=$Stage", "--data-root=$staleRoot", "--recover-only", "--test-mode", "--json"
    )
    Assert-True "no-journal-cleanup-exit" ($cleanup.ExitCode -eq 0) "exit=$($cleanup.ExitCode) out=$($cleanup.Text)"
    $staleLeft = @(Get-ChildItem -LiteralPath $staleBackups -Force | Where-Object { $_.Name -like ".restore*" }).Count
    Assert-True "no-journal-cleanup-removed" ($staleLeft -eq 0) "left=$staleLeft"
} finally {
    foreach ($server in $mysqlServers) { Stop-TestServer $server }
}

$summary = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "restore-matrix.json") ((ConvertTo-Json -InputObject $summary -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("OFF-06_RESTORE_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-06_RESTORE_PASS $OutDir"
