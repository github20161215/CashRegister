<#
.SYNOPSIS
OFF-06 manual backup entry over LishoufuSvc.

Starts config-service.php on a disposable loopback port with a minimal
tbl_cashiers database and a fake backup-now script, then verifies:
  * manager/owner token -> POST /backup/now returns the backup report;
  * staff -> 403, missing token -> 401, expired token -> 401;
  * GET -> 405, request parameters -> 400;
  * a failing backup -> 500 and an audit entry;
  * a missing backup script -> 500 E_BACKUP_UNAVAILABLE;
  * /config/server-address still works (route regression).
#>
param(
    [string]$OutDir = "",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$MysqlExe = "",
    [string]$ServiceScript = "",
    [int]$Port = 8083
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-06-2026-11-01/backup-now-http" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $RepoRoot "offline/staging/server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $RepoRoot "offline/staging/server/php/php.ini" }
if ($MysqlExe -eq "") { $MysqlExe = Join-Path $RepoRoot "offline/staging/server/mysql/bin/mysql.exe" }
if ($ServiceScript -eq "") { $ServiceScript = Join-Path $RepoRoot "offline/services/config-service.php" }

$Root = Join-Path $OutDir "programdata"
$ConfigPath = Join-Path $Root "config/server.json"
$AuditLog = Join-Path $Root "data/logs/lishoufu-svc.log"
$FakeScript = Join-Path $OutDir "fake-backup-now.ps1"
$FailScript = Join-Path $OutDir "fake-backup-fail.ps1"
$MissingScript = Join-Path $OutDir "does-not-exist.ps1"
$MysqlCnf = Join-Path $OutDir "mysql-client.cnf"
$DbName = "cashreg_off06_now_" + ([guid]::NewGuid().ToString("N").Substring(0, 8))
$DbUser = "wsluser"
$DbPass = "wsluser"
$BaseUrl = "http://127.0.0.1:$Port"
$ManagerToken = "OFF06-MANAGER-TOKEN"
$StaffToken = "OFF06-STAFF-TOKEN"
$ExpiredToken = "OFF06-EXPIRED-TOKEN"

$failures = New-Object System.Collections.Generic.List[string]
$results = New-Object System.Collections.Generic.List[object]

function Assert-True([string]$Name, [bool]$Condition, [string]$Detail = "") {
    $results.Add([pscustomobject]@{ name = $Name; pass = $Condition; detail = $Detail })
    if (-not $Condition) { $script:failures.Add("$Name $Detail") }
}
function Write-Utf8([string]$Path, [string]$Text) {
    $parent = Split-Path -Parent $Path
    if ($parent -and -not (Test-Path -LiteralPath $parent)) { New-Item -ItemType Directory -Force -Path $parent | Out-Null }
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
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
function Invoke-Mysql([string[]]$Arguments) {
    $parts = @("--defaults-extra-file=$MysqlCnf") + $Arguments | ForEach-Object { Quote-Arg ([string]$_) }
    return Invoke-Process $MysqlExe ($parts -join " ")
}
function Import-SqlFile([string]$SqlFile) {
    $inner = "`"$MysqlExe`" --defaults-extra-file=$MysqlCnf --default-character-set=utf8mb4 < `"$SqlFile`""
    return Invoke-Process "cmd.exe" "/c `"$inner`""
}
function Stop-TestPort {
    try {
        Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue |
            ForEach-Object { Stop-Process -Id $_.OwningProcess -Force -ErrorAction SilentlyContinue }
    } catch { }
    Start-Sleep -Milliseconds 300
}
function Start-ServiceProcess([hashtable]$overrides) {
    $saved = @{}
    foreach ($key in $overrides.Keys) {
        $saved[$key] = [Environment]::GetEnvironmentVariable($key, "Process")
        [Environment]::SetEnvironmentVariable($key, [string]$overrides[$key], "Process")
    }
    try {
        $args = @("-c", $PhpIni, $ServiceScript)
        $p = Start-Process -FilePath $PhpExe -ArgumentList $args -PassThru -WindowStyle Hidden
    } finally {
        foreach ($key in $saved.Keys) { [Environment]::SetEnvironmentVariable($key, $saved[$key], "Process") }
    }
    for ($i = 0; $i -lt 40; $i++) {
        Start-Sleep -Milliseconds 250
        try {
            $r = Invoke-WebRequest -UseBasicParsing -Uri "$BaseUrl/health" -TimeoutSec 2
            if ($r.StatusCode -eq 200) { return $p }
        } catch { }
    }
    throw "config service did not become healthy (pid=$($p.Id))"
}
function Invoke-Raw([string]$name, [string]$method, [string]$path, [string]$token, [string]$body) {
    Add-Type -AssemblyName System.Net.Http | Out-Null
    $client = [System.Net.Http.HttpClient]::new()
    $httpMethod = if ($method -eq "Get") { [System.Net.Http.HttpMethod]::Get } else { [System.Net.Http.HttpMethod]::Post }
    $request = [System.Net.Http.HttpRequestMessage]::new($httpMethod, "$BaseUrl$path")
    if ($body -ne "") { $request.Content = [System.Net.Http.StringContent]::new($body, [System.Text.Encoding]::UTF8, "application/json") }
    if ($token -ne "") { $request.Headers.Authorization = [System.Net.Http.Headers.AuthenticationHeaderValue]::new("Bearer", $token) }
    try {
        $response = $client.SendAsync($request).GetAwaiter().GetResult()
        $status = [int]$response.StatusCode
        $content = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
    } catch {
        $status = 0; $content = $_.Exception.Message
    } finally { $client.Dispose(); $request.Dispose() }
    $results.Add([pscustomobject]@{ name = $name; status = $status; body = $content })
    Write-Utf8 (Join-Path $OutDir "$name.raw.txt") ("HTTP $status`r`n$content")
    return [pscustomobject]@{ Status = $status; Body = $content }
}

foreach ($required in @($PhpExe, $PhpIni, $MysqlExe, $ServiceScript)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
if (Test-Path -LiteralPath $OutDir) { Remove-Item -LiteralPath $OutDir -Recurse -Force -ErrorAction SilentlyContinue }
New-Item -ItemType Directory -Force -Path (Split-Path -Parent $ConfigPath), (Split-Path -Parent $AuditLog) | Out-Null
Write-Utf8 $MysqlCnf "[client]`nuser=$DbUser`npassword=$DbPass`nhost=127.0.0.1`nport=3306`n"
Write-Utf8 $ConfigPath ('{"url":"http://127.0.0.1:8081/"}' + "`n")

$sql = @"
DROP DATABASE IF EXISTS ``$DbName``;
CREATE DATABASE ``$DbName`` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
USE ``$DbName``;
CREATE TABLE tbl_cashiers (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  employee_no VARCHAR(32) NOT NULL,
  role VARCHAR(16) NOT NULL,
  status VARCHAR(16) NOT NULL,
  token VARCHAR(128) NOT NULL,
  token_expires_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_token (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO tbl_cashiers(employee_no,role,status,token,token_expires_at)
VALUES('M001',CONVERT(0xE88081E69DBF USING utf8mb4),CONVERT(0xE6ADA3E5B8B8 USING utf8mb4),'$ManagerToken',DATE_ADD(NOW(),INTERVAL 1 DAY)),
      ('S001',CONVERT(0xE59198E5B7A5 USING utf8mb4),CONVERT(0xE6ADA3E5B8B8 USING utf8mb4),'$StaffToken',DATE_ADD(NOW(),INTERVAL 1 DAY)),
      ('M002',CONVERT(0xE5BA97E995BF USING utf8mb4),CONVERT(0xE6ADA3E5B8B8 USING utf8mb4),'$ExpiredToken',DATE_SUB(NOW(),INTERVAL 1 DAY));
"@
$sqlFile = Join-Path $OutDir "setup.sql"
Write-Utf8 $sqlFile $sql
$setup = Import-SqlFile $sqlFile
if ($setup.ExitCode -ne 0) { throw "cannot create test database: $($setup.Text)" }

$goodScript = @'
param([string]$InstallRoot, [string]$DataRoot, [switch]$Json)
$result = [ordered]@{
    ok = $true; trigger = "manual"; container = (Join-Path $DataRoot "backups/manual/fake.lsfbak")
    mode = "local-only"; containerSha256 = ("a" * 64); files = 1
}
Write-Output ($result | ConvertTo-Json -Compress)
exit 0
'@
Write-Utf8 $FakeScript ($goodScript + "`n")
$failContent = @'
param([string]$InstallRoot, [string]$DataRoot, [switch]$Json)
[Console]::Error.WriteLine("BACKUP_SCHEDULED_FAIL fake failure")
exit 2
'@
Write-Utf8 $FailScript ($failContent + "`n")

$p = $null
$dbDropped = $false
try {
    Stop-TestPort
    $p = Start-ServiceProcess @{
        LSF_CONFIG_PORT = "$Port"; LSF_CONFIG_PATH = $ConfigPath; LSF_AUDIT_LOG = $AuditLog
        LSF_DB_DSN = "mysql:host=127.0.0.1;port=3306;dbname=$DbName;charset=utf8mb4"
        LSF_DB_USER = $DbUser; LSF_DB_PASS = $DbPass
        LSF_INSTALL_ROOT = $OutDir; LSF_BACKUP_NOW_SCRIPT = $FakeScript
    }

    $manager = Invoke-Raw "backup-now-manager" "Post" "/backup/now" $ManagerToken '{}'
    $managerJson = $null; try { $managerJson = $manager.Body | ConvertFrom-Json } catch { }
    Assert-True "backup-now-manager" ($manager.Status -eq 200 -and [bool]$managerJson.success -and
        [bool]$managerJson.data.ok -and [string]$managerJson.data.trigger -eq "manual") "status=$($manager.Status) body=$($manager.Body)"
    $configStill = Invoke-Raw "config-regression" "Post" "/config/server-address" $ManagerToken '{"url":"http://127.0.0.1:8081/"}'
    Assert-True "config-route-regression" ($configStill.Status -eq 200) "status=$($configStill.Status) body=$($configStill.Body)"
    Assert-True "backup-now-params-rejected" ((Invoke-Raw "backup-now-params" "Post" "/backup/now" $ManagerToken '{"path":"C:\\evil"}').Status -eq 400) "parameter accepted"
    Assert-True "backup-now-no-token" ((Invoke-Raw "backup-now-no-token" "Post" "/backup/now" "" '{}').Status -eq 401) "no-token status"
    Assert-True "backup-now-staff" ((Invoke-Raw "backup-now-staff" "Post" "/backup/now" $StaffToken '{}').Status -eq 403) "staff status"
    Assert-True "backup-now-expired" ((Invoke-Raw "backup-now-expired" "Post" "/backup/now" $ExpiredToken '{}').Status -eq 401) "expired status"
    Assert-True "backup-now-get" ((Invoke-Raw "backup-now-get" "Get" "/backup/now" $ManagerToken "").Status -eq 405) "GET status"

    $audit = Get-Content -LiteralPath $AuditLog -Raw -ErrorAction SilentlyContinue
    Assert-True "backup-now-audit" ($audit -match '"event":"backup_now"' -and $audit -match '"ok":true') "audit=$audit"

    # Restart with the failing script.
    Stop-TestPort
    if ($p -and -not $p.HasExited) { Stop-Process -Id $p.Id -Force -ErrorAction SilentlyContinue }
    $p = Start-ServiceProcess @{
        LSF_CONFIG_PORT = "$Port"; LSF_CONFIG_PATH = $ConfigPath; LSF_AUDIT_LOG = $AuditLog
        LSF_DB_DSN = "mysql:host=127.0.0.1;port=3306;dbname=$DbName;charset=utf8mb4"
        LSF_DB_USER = $DbUser; LSF_DB_PASS = $DbPass
        LSF_INSTALL_ROOT = $OutDir; LSF_BACKUP_NOW_SCRIPT = $FailScript
    }
    $failed = Invoke-Raw "backup-now-failed" "Post" "/backup/now" $ManagerToken '{}'
    Assert-True "backup-now-failure" ($failed.Status -eq 500 -and $failed.Body -match "E_BACKUP_FAILED") "status=$($failed.Status) body=$($failed.Body)"

    # Restart with a missing script.
    Stop-TestPort
    if ($p -and -not $p.HasExited) { Stop-Process -Id $p.Id -Force -ErrorAction SilentlyContinue }
    $p = Start-ServiceProcess @{
        LSF_CONFIG_PORT = "$Port"; LSF_CONFIG_PATH = $ConfigPath; LSF_AUDIT_LOG = $AuditLog
        LSF_DB_DSN = "mysql:host=127.0.0.1;port=3306;dbname=$DbName;charset=utf8mb4"
        LSF_DB_USER = $DbUser; LSF_DB_PASS = $DbPass
        LSF_INSTALL_ROOT = $OutDir; LSF_BACKUP_NOW_SCRIPT = $MissingScript
    }
    $missing = Invoke-Raw "backup-now-missing-script" "Post" "/backup/now" $ManagerToken '{}'
    Assert-True "backup-now-unavailable" ($missing.Status -eq 500 -and $missing.Body -match "E_BACKUP_FAILED") "status=$($missing.Status) body=$($missing.Body)"
} finally {
    Stop-TestPort
    if ($p -and -not $p.HasExited) { Stop-Process -Id $p.Id -Force -ErrorAction SilentlyContinue }
    $drop = Invoke-Mysql @("-e", "DROP DATABASE IF EXISTS ``$DbName``")
    $dbDropped = ($drop.ExitCode -eq 0)
    Remove-Item -LiteralPath $FakeScript, $FailScript, $MysqlCnf, $sqlFile -Force -ErrorAction SilentlyContinue
}

$report = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    database = $DbName
    databaseDropped = $dbDropped
    checks = $results.Count
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "backup-now-http-results.json") ((ConvertTo-Json -InputObject $report -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("OFF-06_BACKUP_NOW_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-06_BACKUP_NOW_PASS $OutDir ($($results.Count) checks)"
exit 0
