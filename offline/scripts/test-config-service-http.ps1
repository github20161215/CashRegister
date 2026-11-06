param(
    [string]$BaseUrl = "http://127.0.0.1:8082",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$ServiceScript = "",
    [string]$ConfigPath = "",
    [string]$AuditLog = "",
    [string]$DbDsn = "",
    [string]$DbUser = "wsluser",
    [string]$DbPass = "wsluser",
    [string]$ManagerToken = "",
    [string]$StaffToken = "",
    [string]$ExpiredToken = "",
    [string]$OutDir = ""
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-02-2026-10-31/http-test" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $RepoRoot "offline/staging/server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $RepoRoot "offline/staging/server/php/php.ini" }
if ($ServiceScript -eq "") { $ServiceScript = Join-Path $RepoRoot "offline/services/config-service.php" }
if ($ConfigPath -eq "") { $ConfigPath = Join-Path $OutDir "server.json" }
if ($AuditLog -eq "") { $AuditLog = Join-Path $OutDir "audit.log" }
if ($DbDsn -eq "") { $DbDsn = "mysql:host=127.0.0.1;port=3306;dbname=cashreg_task_final_20261031;charset=utf8mb4" }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
$failures = New-Object System.Collections.Generic.List[string]
$results = New-Object System.Collections.Generic.List[object]

function Stop-Port8082 {
    try {
        Get-NetTCPConnection -LocalPort 8082 -State Listen -ErrorAction SilentlyContinue |
            ForEach-Object { Stop-Process -Id $_.OwningProcess -Force -ErrorAction SilentlyContinue }
    } catch {
        Get-Process php -ErrorAction SilentlyContinue | Stop-Process -Force -ErrorAction SilentlyContinue
    }
    Start-Sleep -Milliseconds 400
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
    if ($body -ne "") {
        $request.Content = [System.Net.Http.StringContent]::new($body, [System.Text.Encoding]::UTF8, "application/json")
    }
    if ($token -ne "") {
        $request.Headers.Authorization = [System.Net.Http.Headers.AuthenticationHeaderValue]::new("Bearer", $token)
    }
    try {
        $response = $client.SendAsync($request).GetAwaiter().GetResult()
        $status = [int]$response.StatusCode
        $content = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
    } catch {
        $status = 0
        $content = $_.Exception.Message
    } finally {
        $client.Dispose(); $request.Dispose()
    }
    $results.Add([pscustomobject]@{ name = $name; status = $status; body = $content })
    [System.IO.File]::WriteAllText((Join-Path $OutDir "$name.raw.txt"), "HTTP $status`r`n$content",
        (New-Object System.Text.UTF8Encoding($false)))
    return $status
}

function Assert-Status([string]$name, [int]$actual, [int]$expected) {
    if ($actual -ne $expected) { $script:failures.Add("$name expected=$expected actual=$actual") }
}

function Test-IsElevated {
    $principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
    return $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

function Set-ProductionConfigAcl([string]$Path) {
    $grants = @('*S-1-5-18:F', '*S-1-5-32-544:F', '*S-1-5-32-545:R')
    # Installed DACL: SYSTEM/Administrators full control, Users read-only.
    # The real writer is LocalSystem (WinSW). An elevated run (clean VM/OFF-08)
    # can use that DACL verbatim. An unelevated run needs one explicit
    # test-harness ACE; the Users:R ACE and /inheritance:r still match install.
    if (-not (Test-IsElevated)) {
        $meSid = ([Security.Principal.WindowsIdentity]::GetCurrent()).User.Value
        $grants += "*$($meSid):F"
    }
    & icacls.exe $Path /inheritance:r /grant:r @grants | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "cannot apply production test ACL to $Path" }
}

function Assert-ProductionConfigAcl([string]$Path) {
    $aclText = (& icacls.exe $Path 2>&1 | Out-String)
    $aclExit = $LASTEXITCODE
    [IO.File]::WriteAllText((Join-Path $OutDir 'server-json-acl.txt'), $aclText,
        (New-Object System.Text.UTF8Encoding($false)))
    if ($aclExit -ne 0) { $script:failures.Add("icacls failed for $Path (exit $aclExit)"); return }
    $usersLines = @(($aclText -split "`r?`n") | Where-Object { $_ -match 'BUILTIN\\Users|S-1-5-32-545' })
    if ($usersLines.Count -eq 0) {
        $script:failures.Add("server.json lost the Users ACE after File.Replace")
        return
    }
    $usersAce = ($usersLines -join ' ')
    if ($usersAce -notmatch '\(R\)' -or $usersAce -match '\((?:F|M|W)\)') {
        $script:failures.Add("server.json Users ACE is not read-only after File.Replace: $($usersAce.Trim())")
    }
}

if ($ManagerToken -eq "" -or $StaffToken -eq "" -or $ExpiredToken -eq "") {
    throw "ManagerToken, StaffToken and ExpiredToken are required for the 200/403/401 assertions"
}

$body = '{"url":"http://127.0.0.1:8081/","lanUrl":"http://127.0.0.1:8081/"}'
$oldBody = '{"url":"http://old.local/","lanUrl":"http://old.local/"}'
New-Item -ItemType Directory -Force -Path (Split-Path -Parent $ConfigPath) | Out-Null
Set-Content -Path $ConfigPath -Value $oldBody -Encoding utf8
Set-ProductionConfigAcl $ConfigPath

Stop-Port8082
$p = $null
try {
    $p = Start-ServiceProcess @{
        LSF_CONFIG_PORT = "8082"; LSF_CONFIG_PATH = $ConfigPath; LSF_AUDIT_LOG = $AuditLog
        LSF_DB_DSN = $DbDsn; LSF_DB_USER = $DbUser; LSF_DB_PASS = $DbPass
    }
    $sourceSha = (Get-FileHash -Algorithm SHA256 $ServiceScript).Hash.ToLowerInvariant()
    $listener = Get-NetTCPConnection -LocalPort 8082 -State Listen -ErrorAction SilentlyContinue |
        Select-Object -First 1
    $listenerPid = if ($listener) { $listener.OwningProcess } else { 0 }
    $listenerMatches = ($listenerPid -eq $p.Id)
    [System.IO.File]::WriteAllText((Join-Path $OutDir "process-info.json"), (@{
        pid = $p.Id; listenerPid = $listenerPid; listenerMatches = $listenerMatches
        source = $ServiceScript; sourceSha256 = $sourceSha; configPath = $ConfigPath
    } | ConvertTo-Json), (New-Object System.Text.UTF8Encoding($false)))
    if (-not $listenerMatches) {
        throw "listener PID $listenerPid does not match started process $($p.Id); refusing to test an old service"
    }

    Assert-Status "health" (Invoke-Raw "health" "Get" "/health" "" "") 200
    Assert-Status "no-token" (Invoke-Raw "no-token" "Post" "/config/server-address" "" $body) 401
    if ($StaffToken -ne "") { Assert-Status "staff" (Invoke-Raw "staff" "Post" "/config/server-address" $StaffToken $body) 403 }
    if ($ExpiredToken -ne "") { Assert-Status "expired" (Invoke-Raw "expired" "Post" "/config/server-address" $ExpiredToken $body) 401 }
    Assert-Status "invalid-url" (Invoke-Raw "invalid-url" "Post" "/config/server-address" $ManagerToken '{"url":"file:///etc/passwd"}') 400
    Assert-Status "manager" (Invoke-Raw "manager" "Post" "/config/server-address" $ManagerToken $body) 200
    $target = Get-Content -Path $ConfigPath -Raw | ConvertFrom-Json
    if ($target.url -ne "http://127.0.0.1:8081/") { $failures.Add("target URL not updated") }
    if (-not (Test-Path "$ConfigPath.bak")) { $failures.Add("backup .bak missing") }
    # File.Replace must preserve the installed DACL, including Users:R.
    Assert-ProductionConfigAcl $ConfigPath

    Stop-Port8082
    if ($p -and -not $p.HasExited) { Stop-Process -Id $p.Id -Force -ErrorAction SilentlyContinue }
    $p = Start-ServiceProcess @{
        LSF_CONFIG_PORT = "8082"; LSF_CONFIG_PATH = $ConfigPath; LSF_AUDIT_LOG = $AuditLog
        LSF_DB_DSN = $DbDsn; LSF_DB_USER = $DbUser; LSF_DB_PASS = $DbPass
        LSF_CONFIG_TEST_FAIL_REPLACE = "1"
    }
    $before = Get-Content -Path $ConfigPath -Raw
    Assert-Status "replace-fail" (Invoke-Raw "replace-fail" "Post" "/config/server-address" $ManagerToken '{"url":"http://FAIL.local/"}') 500
    if ((Get-Content -Path $ConfigPath -Raw) -ne $before) { $failures.Add("replace failure changed target") }
} finally {
    Stop-Port8082
    if ($p -and -not $p.HasExited) { Stop-Process -Id $p.Id -Force -ErrorAction SilentlyContinue }
}

[System.IO.File]::WriteAllText((Join-Path $OutDir "config-service-results.json"), ($results | ConvertTo-Json -Depth 5), (New-Object System.Text.UTF8Encoding($false)))
if ($failures.Count -gt 0) {
    $failures | Set-Content (Join-Path $OutDir "failures.txt") -Encoding utf8
    Write-Error ("HTTP ASSERTIONS FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-02_CONFIG_HTTP_PASS $OutDir"
