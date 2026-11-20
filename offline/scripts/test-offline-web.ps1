<#
.SYNOPSIS
OFF-05 four-end static routing + localhost/LAN listener test.

Starts the staged PHP-CGI and nginx on test ports, then verifies:
  * customer H5 at /, boss at /boss/, KDS at /kds/, waiter at /waiter/;
  * index.html is no-cache, assets uploads and /index.php work;
  * direct .php execution is denied;
  * configure-nginx.ps1 defaults to 0.0.0.0 so both 127.0.0.1 and the real LAN
    address answer without any manual switch;
  * switch-nginx-listen.ps1 can still return to 127.0.0.1-only and back, with
    real LAN-address HTTP checks, and LAN mode no longer needs -AllowLan.

It never binds 8081 (test-only port) and does not touch the production firewall.
#>
param(
    [int]$Port = 8181,
    [int]$FastcgiPort = 9100,
    [string]$OutDir = "",
    [string]$LanIp = "",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$NginxExe = "",
    [string]$Stage = ""
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-05-2026-10-31/web" }
if ($Stage -eq "") { $Stage = Join-Path $RepoRoot "offline/staging" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $Stage "server/php/php-cgi.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $Stage "server/php/php.ini" }
if ($NginxExe -eq "") { $NginxExe = Join-Path $Stage "server/nginx/nginx.exe" }
$NginxRoot = Join-Path $Stage "server/nginx"
$ConfDir = Join-Path $NginxRoot "conf"
$DataRoot = Join-Path $OutDir "programdata"
$ResponsesDir = Join-Path $OutDir "responses"
$Configure = Join-Path $RepoRoot "offline/scripts/configure-nginx.ps1"
$Switch = Join-Path $RepoRoot "offline/scripts/switch-nginx-listen.ps1"

$failures = New-Object System.Collections.Generic.List[string]
$results = New-Object System.Collections.Generic.List[object]
$nginxStarted = $false
$phpStarted = $false

function Assert-True([string]$Name, [bool]$Condition, [string]$Detail = "") {
    $results.Add([pscustomobject]@{ name = $Name; pass = $Condition; detail = $Detail })
    if (-not $Condition) { $script:failures.Add("$Name $Detail") }
}
function Write-Utf8([string]$Path, [string]$Text) {
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}
# Run a child PowerShell script without PowerShell's NativeCommandError
# semantics swallowing its exit code / stderr.
function Invoke-PowerShellFile([string]$ScriptPath, [hashtable]$Parameters) {
    $argParts = @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", ('"' + $ScriptPath + '"'))
    foreach ($key in $Parameters.Keys) {
        $value = $Parameters[$key]
        if ($value -is [switch] -or $value -is [bool]) {
            if ([bool]$value) { $argParts += "-$key" }
        } else {
            $argParts += "-$key"
            $argParts += ('"' + ([string]$value) + '"')
        }
    }
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = "powershell.exe"
    $psi.Arguments = ($argParts -join " ")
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
function Invoke-Http([string]$Name, [string]$Url, [int]$TimeoutSeconds = 5) {
    Add-Type -AssemblyName System.Net.Http | Out-Null
    $client = [System.Net.Http.HttpClient]::new()
    $client.Timeout = [TimeSpan]::FromSeconds($TimeoutSeconds)
    try {
        $r = $client.GetAsync($Url).GetAwaiter().GetResult()
        $status = [int]$r.StatusCode
        $text = $r.Content.ReadAsStringAsync().GetAwaiter().GetResult()
        $contentType = [string]$r.Content.Headers.ContentType
        $cacheControl = if ($null -ne $r.Headers.CacheControl) { $r.Headers.CacheControl.ToString() } else { "" }
    } catch {
        $status = 0
        $text = $_.Exception.GetBaseException().Message
        $contentType = ""
        $cacheControl = ""
    } finally {
        $client.Dispose()
    }
    Write-Utf8 (Join-Path $ResponsesDir "$Name.raw.txt") ("HTTP $status`r`n$text")
    return [pscustomobject]@{ Status = $status; Text = $text; ContentType = $contentType; CacheControl = $cacheControl }
}
function Wait-HttpOk([string]$Url, [int]$Attempts = 40) {
    for ($i = 0; $i -lt $Attempts; $i++) {
        $r = Invoke-Http "wait" $Url 2
        if ($r.Status -eq 200) { return $true }
        Start-Sleep -Milliseconds 250
    }
    return $false
}
function Stop-Port([int]$PortNumber) {
    try {
        Get-NetTCPConnection -LocalPort $PortNumber -State Listen -ErrorAction SilentlyContinue |
            ForEach-Object { Stop-Process -Id $_.OwningProcess -Force -ErrorAction SilentlyContinue }
    } catch { }
}
function Get-LanIp {
    $route = Get-NetRoute -DestinationPrefix "0.0.0.0/0" -ErrorAction SilentlyContinue |
        Sort-Object -Property RouteMetric, ifIndex | Select-Object -First 1
    $ip = $null
    if ($route) {
        $ip = Get-NetIPAddress -InterfaceIndex $route.InterfaceIndex -AddressFamily IPv4 -ErrorAction SilentlyContinue |
            Where-Object { $_.IPAddress -notmatch '^(127\.|169\.254\.|0\.)' } |
            Select-Object -First 1 -ExpandProperty IPAddress
    }
    if (-not $ip) {
        $ip = Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue |
            Where-Object { $_.IPAddress -notmatch '^(127\.|169\.254\.|0\.)' } |
            Select-Object -First 1 -ExpandProperty IPAddress
    }
    return [string]$ip
}

foreach ($required in @($PhpExe, $PhpIni, $NginxExe, $Configure, $Switch,
        (Join-Path $Stage "server/backend/web/index.php"),
        (Join-Path $Stage "web/h5/index.html"), (Join-Path $Stage "web/boss/index.html"),
        (Join-Path $Stage "web/kds/index.html"), (Join-Path $Stage "web/waiter/index.html"))) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
if ($LanIp -eq "") { $LanIp = Get-LanIp }
if ($LanIp -notmatch '^\d{1,3}(\.\d{1,3}){3}$' -or $LanIp -match '^127\.') {
    throw "could not determine a non-loopback LAN IPv4 address"
}
if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) {
    throw "test port $Port is already listening"
}
if (Get-NetTCPConnection -LocalPort $FastcgiPort -State Listen -ErrorAction SilentlyContinue) {
    throw "FastCGI test port $FastcgiPort is already listening"
}

if (Test-Path -LiteralPath $OutDir) { Remove-Item -LiteralPath $OutDir -Recurse -Force }
New-Item -ItemType Directory -Force -Path $OutDir, $DataRoot, $ResponsesDir, (Join-Path $DataRoot "data/uploads") | Out-Null
Set-Content -LiteralPath (Join-Path $DataRoot "data/uploads/probe.txt") -Value "off05-upload-ok" -Encoding ascii -NoNewline
$results.Add([pscustomobject]@{ name = "testConfig"; pass = $true; detail = "port=$Port fastcgi=$FastcgiPort lanIp=$LanIp stage=$Stage" })

$php = $null
$nginxResult = $null
try {
    # No -Mode: installer default must be LAN listening without any manual gate.
    $configureResult = Invoke-PowerShellFile $Configure @{
        InstallRoot = $Stage; DataRoot = $DataRoot; Port = $Port; FastcgiPort = $FastcgiPort
    }
    $configureOut = $configureResult.Output
    $configureExit = $configureResult.ExitCode
    Write-Utf8 (Join-Path $OutDir "configure.out.txt") $configureOut
    Assert-True "configure-default" ($configureExit -eq 0 -and $configureOut -match "NGINX_CONFIG_OK") "exit=$configureExit out=$configureOut"
    Assert-True "configure-default-listen-lan" ((Get-Content -LiteralPath (Join-Path $ConfDir "listen.active.conf") -Raw) -match "listen 0\.0\.0\.0:$Port;") "active=$(Get-Content (Join-Path $ConfDir 'listen.active.conf') -Raw)"

    $phpOut = Join-Path $OutDir "php-cgi.out.log"
    $phpErr = Join-Path $OutDir "php-cgi.err.log"
    $php = Start-Process -FilePath $PhpExe -ArgumentList @("-c", $PhpIni, "-b", "127.0.0.1:$FastcgiPort") `
        -PassThru -WindowStyle Hidden -RedirectStandardOutput $phpOut -RedirectStandardError $phpErr
    $phpStarted = $true
    for ($i = 0; $i -lt 40; $i++) {
        Start-Sleep -Milliseconds 250
        if (Get-NetTCPConnection -LocalPort $FastcgiPort -State Listen -ErrorAction SilentlyContinue) { break }
    }
    Assert-True "php-cgi-listening" ($null -ne (Get-NetTCPConnection -LocalPort $FastcgiPort -State Listen -ErrorAction SilentlyContinue)) "port=$FastcgiPort"

    $nginxOut = Join-Path $OutDir "nginx.out.log"
    $nginxErr = Join-Path $OutDir "nginx.err.log"
    $p = Start-Process -FilePath $NginxExe -ArgumentList @("-p", "$($NginxRoot.Replace('\','/'))/", "-c", "conf/nginx.conf") `
        -PassThru -WindowStyle Hidden -RedirectStandardOutput $nginxOut -RedirectStandardError $nginxErr
    $nginxStarted = $true
    Assert-True "nginx-started" (Wait-HttpOk "http://127.0.0.1:$Port/") "answered on $Port"

    # 1. Four static sites.
    foreach ($site in @(
            @("h5-root", "http://127.0.0.1:$Port/"),
            @("boss-root", "http://127.0.0.1:$Port/boss/"),
            @("kds-root", "http://127.0.0.1:$Port/kds/"),
            @("waiter-root", "http://127.0.0.1:$Port/waiter/"))) {
        $r = Invoke-Http $site[0] $site[1]
        Assert-True $site[0] ($r.Status -eq 200 -and $r.Text -match '<div id="app"') "status=$($r.Status) type=$($r.ContentType)"
        Assert-True "$($site[0])-html" ($r.ContentType -match 'text/html') "type=$($r.ContentType)"
    }
    $r = Invoke-Http "boss-redirect" "http://127.0.0.1:$Port/boss" 5
    Assert-True "boss-redirect" ($r.Status -eq 200 -and $r.Text -match '<div id="app"') "status=$($r.Status)"

    $r = Invoke-Http "h5-index-cache" "http://127.0.0.1:$Port/index.html"
    Assert-True "h5-index-nocache" ($r.Status -eq 200 -and $r.CacheControl -match 'no-cache') "status=$($r.Status) cache=$($r.CacheControl)"
    $r = Invoke-Http "boss-index-cache" "http://127.0.0.1:$Port/boss/index.html"
    Assert-True "boss-index-nocache" ($r.Status -eq 200 -and $r.CacheControl -match 'no-cache') "status=$($r.Status) cache=$($r.CacheControl)"

    # 2. Static assets and PHP entry point.
    foreach ($site in @(@("h5", ""), @("boss", "boss/"), @("kds", "kds/"), @("waiter", "waiter/"))) {
        $asset = Get-ChildItem -LiteralPath (Join-Path $Stage "web/$($site[0])/assets") -File | Select-Object -First 1
        $r = Invoke-Http "$($site[0])-asset" "http://127.0.0.1:$Port/$($site[1])assets/$($asset.Name)"
        Assert-True "$($site[0])-asset" ($r.Status -eq 200 -and $r.ContentType -notmatch 'text/html') "status=$($r.Status) type=$($r.ContentType)"
        Assert-True "$($site[0])-asset-cache" ($r.CacheControl -match 'max-age=604800') "cache=$($r.CacheControl)"
        $missing = Invoke-Http "$($site[0])-missing-asset" "http://127.0.0.1:$Port/$($site[1])assets/off05-missing.js"
        Assert-True "$($site[0])-missing-asset-404" ($missing.Status -eq 404) "status=$($missing.Status)"
    }
    $r = Invoke-Http "ping" "http://127.0.0.1:$Port/index.php?r=tblgoods/ping"
    Assert-True "php-ping" ($r.Status -eq 200 -and $r.Text -match 'pong') "status=$($r.Status) body=$($r.Text)"
    $r = Invoke-Http "php-direct" "http://127.0.0.1:$Port/foo.php"
    Assert-True "php-direct-denied" ($r.Status -eq 404) "status=$($r.Status)"
    $r = Invoke-Http "uploads" "http://127.0.0.1:$Port/uploads/probe.txt"
    Assert-True "uploads" ($r.Status -eq 200 -and $r.Text -eq "off05-upload-ok") "status=$($r.Status) body=$($r.Text)"

    # 3. Default LAN listener: host loopback and the real LAN address both answer.
    $lanUrl = "http://$LanIp`:$Port/"
    $r = Invoke-Http "default-lan-address-open" $lanUrl 5
    Assert-True "default-lan-address-open" ($r.Status -eq 200 -and $r.Text -match '<div id="app"') "lanStatus=$($r.Status)"
    foreach ($site in @(
            @("boss", "http://$LanIp`:$Port/boss/"),
            @("kds", "http://$LanIp`:$Port/kds/"),
            @("waiter", "http://$LanIp`:$Port/waiter/"))) {
        $r = Invoke-Http "default-lan-$($site[0])-open" $site[1] 5
        Assert-True "default-lan-$($site[0])-open" ($r.Status -eq 200 -and $r.Text -match '<div id="app"') "status=$($r.Status)"
    }
    $r = Invoke-Http "default-lan-ping" "http://$LanIp`:$Port/index.php?r=tblgoods/ping" 8
    Assert-True "default-lan-ping" ($r.Status -eq 200 -and $r.Text -match 'pong') "status=$($r.Status) body=$($r.Text)"
    $r = Invoke-Http "default-local-address-open" "http://127.0.0.1:$Port/" 5
    Assert-True "default-local-address-open" ($r.Status -eq 200) "status=$($r.Status)"
    $listen = @(Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue |
        Select-Object -ExpandProperty LocalAddress -Unique)
    Assert-True "default-listener-0.0.0.0" ($listen -contains "0.0.0.0" -or $listen -contains "::") "listen=$($listen -join ',')"

    # 4. LAN mode can be re-applied without the old -AllowLan gate.
    $lanSwitch = Invoke-PowerShellFile $Switch @{
        InstallRoot = $Stage; DataRoot = $DataRoot; Mode = "lan"; Port = $Port
    }
    $switchOut = $lanSwitch.Output
    $switchExit = $lanSwitch.ExitCode
    Write-Utf8 (Join-Path $OutDir "switch-lan.out.txt") $switchOut
    Assert-True "switch-lan-without-allowlan" ($switchExit -eq 0 -and $switchOut -match "NGINX_LISTEN_OK") "exit=$switchExit out=$switchOut"
    $switchJson = $null
    try {
        $line = ($switchOut -split "`r?`n" | Where-Object { $_ -match "NGINX_LISTEN_OK " } | Select-Object -First 1)
        if ($line) { $switchJson = ($line.Substring($line.IndexOf("{")) | ConvertFrom-Json) }
    } catch { }
    Assert-True "switch-lan-verified" ($null -ne $switchJson -and [bool]$switchJson.verified) "json=$($switchOut.Trim())"
    $r = Invoke-Http "lan-address-open" $lanUrl 5
    Assert-True "lan-address-open" ($r.Status -eq 200 -and $r.Text -match '<div id="app"') "status=$($r.Status)"
    $r = Invoke-Http "lan-boss-open" "http://$LanIp`:$Port/boss/" 5
    Assert-True "lan-boss-open" ($r.Status -eq 200 -and $r.Text -match '<div id="app"') "status=$($r.Status)"

    # 5. Back to localhost-only.
    $localSwitch = Invoke-PowerShellFile $Switch @{
        InstallRoot = $Stage; DataRoot = $DataRoot; Mode = "local"; Port = $Port
    }
    $switchOut = $localSwitch.Output
    $switchExit = $localSwitch.ExitCode
    Write-Utf8 (Join-Path $OutDir "switch-local.out.txt") $switchOut
    Assert-True "switch-local" ($switchExit -eq 0 -and $switchOut -match "NGINX_LISTEN_OK") "exit=$switchExit out=$switchOut"
    $r = Invoke-Http "lan-address-closed-again" $lanUrl 3
    Assert-True "lan-address-closed-again" ($r.Status -eq 0) "lanStatus=$($r.Status)"
    $r = Invoke-Http "local-address-still-open" "http://127.0.0.1:$Port/" 5
    Assert-True "local-address-still-open" ($r.Status -eq 200) "status=$($r.Status)"
    $auditPath = Join-Path $DataRoot "data/logs/nginx/listen-switch.log"
    $auditText = if (Test-Path -LiteralPath $auditPath) { Get-Content -LiteralPath $auditPath -Raw } else { "" }
    Assert-True "switch-audit-log" ($auditText -match '"ok":true,"mode":"lan"' -and $auditText -match '"ok":true,"mode":"local"') "audit=$auditText"

    # 5b. A broken LAN config must roll back to local, never leave a half-open
    # listener. The staging conf is restored in finally.
    $listenLanPath = Join-Path $ConfDir "listen-lan.conf"
    $listenLanBackup = Get-Content -LiteralPath $listenLanPath -Raw
    try {
        Write-Utf8 $listenLanPath "listen 999.999.999.999:$Port;`n"
        $rollback = Invoke-PowerShellFile $Switch @{
            InstallRoot = $Stage; DataRoot = $DataRoot; Mode = "lan"; AllowLan = $true; Port = $Port
        }
        Write-Utf8 (Join-Path $OutDir "switch-lan-rollback.out.txt") $rollback.Output
        Assert-True "switch-lan-rollback" ($rollback.ExitCode -ne 0 -and $rollback.Output -match "nginx -t failed") "exit=$($rollback.ExitCode) out=$($rollback.Output)"
        Assert-True "switch-lan-rollback-active-local" ((Get-Content -LiteralPath (Join-Path $ConfDir "listen.active.conf") -Raw) -match 'listen 127\.0\.0\.1:') "active=$(Get-Content (Join-Path $ConfDir 'listen.active.conf') -Raw)"
    } finally {
        Write-Utf8 $listenLanPath $listenLanBackup
    }
    $r = Invoke-Http "rollback-local-open" "http://127.0.0.1:$Port/" 5
    Assert-True "rollback-local-open" ($r.Status -eq 200) "status=$($r.Status)"
    $r = Invoke-Http "rollback-lan-closed" $lanUrl 3
    Assert-True "rollback-lan-closed" ($r.Status -eq 0) "lanStatus=$($r.Status)"

    # 6. LAN mode without -AllowLan succeeds (2026-11-20 default behavior).
    $openResult = Invoke-PowerShellFile $Switch @{
        InstallRoot = $Stage; DataRoot = $DataRoot; Mode = "lan"; Port = $Port
    }
    $openOut = $openResult.Output
    $openExit = $openResult.ExitCode
    Write-Utf8 (Join-Path $OutDir "switch-lan-open.out.txt") $openOut
    Assert-True "switch-lan-without-gate" ($openExit -eq 0 -and $openOut -match "NGINX_LISTEN_OK") "exit=$openExit out=$openOut"
    $r = Invoke-Http "no-gate-lan-open" $lanUrl 5
    Assert-True "no-gate-lan-open" ($r.Status -eq 200) "status=$($r.Status)"
} finally {
    try {
        if ($nginxStarted) {
            & $NginxExe -p "$($NginxRoot.Replace('\','/'))/" -c "conf/nginx.conf" -s quit 2>$null | Out-Null
            Start-Sleep -Milliseconds 500
        }
    } catch { }
    Stop-Port $Port
    if ($phpStarted -and $php -and -not $php.HasExited) {
        Stop-Process -Id $php.Id -Force -ErrorAction SilentlyContinue
    }
    Stop-Port $FastcgiPort
}

$summary = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    port = $Port
    fastcgiPort = $FastcgiPort
    lanIp = $LanIp
    stage = $Stage
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "web-results.json") ((ConvertTo-Json -InputObject $summary -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("OFF-05_WEB_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-05_WEB_PASS $OutDir"
