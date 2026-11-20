param(
    [string]$InstallRoot = "C:\Lishoufu",
    [string]$OfflineRoot = "",
    [string]$DataRoot = "C:\ProgramData\Lishoufu",
    [int]$HttpPort = 8081,
    [int]$FastcgiPort = 9000,
    [switch]$SkipStart
)

$ErrorActionPreference = "Stop"
if ($OfflineRoot -eq "") { $OfflineRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot) }
$Source = $PSScriptRoot
$Target = Join-Path $InstallRoot "server\services"
$Diagnostics = "C:\ProgramData\Lishoufu\diagnostics"
$reportPath = Join-Path $Diagnostics "service-start-report.json"
$WinSW = Join-Path $PSScriptRoot "WinSW.NET461.exe"

# Shared Public-network policy (also covered by test-lan-policy.ps1).
$LanPolicyScript = Join-Path $InstallRoot "server\scripts\lan-policy.ps1"
if (-not (Test-Path $LanPolicyScript)) { $LanPolicyScript = Join-Path $OfflineRoot "scripts\lan-policy.ps1" }
if (-not (Test-Path $LanPolicyScript)) { $LanPolicyScript = Join-Path (Split-Path -Parent $PSScriptRoot) "scripts\lan-policy.ps1" }
if (-not (Test-Path $LanPolicyScript)) { throw "lan-policy.ps1 not found under $InstallRoot, $OfflineRoot or $Source" }
. $LanPolicyScript
if (-not (Get-Command Get-LanNetworkPolicy -ErrorAction SilentlyContinue)) {
    throw "Get-LanNetworkPolicy was not loaded from $LanPolicyScript"
}
if (-not (Test-Path $WinSW)) { $WinSW = Join-Path $OfflineRoot "offline\cache\WinSW.NET461.exe" }
if (-not (Test-Path $WinSW)) { $WinSW = Join-Path $OfflineRoot "cache\WinSW.NET461.exe" }
if (-not (Test-Path $WinSW)) { throw "WinSW.NET461.exe not found; download v2.12.0 into offline/cache" }
New-Item -ItemType Directory -Force -Path $Target, $Diagnostics | Out-Null

$services = @("LishoufuMySQL", "LishoufuPHP", "LishoufuWeb", "LishoufuSvc", "LishoufuPrintWorker")

function Copy-UnlessSamePath([string]$SourcePath, [string]$TargetPath) {
    $sourceFull = [IO.Path]::GetFullPath($SourcePath)
    $targetFull = [IO.Path]::GetFullPath($TargetPath)
    if (-not [string]::Equals($sourceFull, $targetFull, [StringComparison]::OrdinalIgnoreCase)) {
        Copy-Item -LiteralPath $sourceFull -Destination $targetFull -Force
    }
}

foreach ($id in $services) {
    Copy-UnlessSamePath $WinSW (Join-Path $Target "$id.exe")
    Copy-UnlessSamePath (Join-Path $Source "$id.xml") (Join-Path $Target "$id.xml")
}
Copy-UnlessSamePath (Join-Path $Source "config-service.php") (Join-Path $Target "config-service.php")

# Render nginx.conf and bind 0.0.0.0 by default so the host, phones and other
# shop-LAN devices can all open the four endpoints (2026-11-20 requirement).
# local-only remains available as an explicit maintenance choice.
$ConfigureScript = Join-Path $InstallRoot "server\scripts\configure-nginx.ps1"
if (-not (Test-Path $ConfigureScript)) {
    $ConfigureScript = Join-Path $OfflineRoot "scripts\configure-nginx.ps1"
}
if (-not (Test-Path $ConfigureScript)) {
    $ConfigureScript = Join-Path (Split-Path -Parent $Source) "scripts\configure-nginx.ps1"
}
if (-not (Test-Path $ConfigureScript)) { throw "configure-nginx.ps1 not found under $InstallRoot, $OfflineRoot or $Source" }
& powershell.exe -NoProfile -ExecutionPolicy Bypass -File $ConfigureScript `
    -InstallRoot $InstallRoot -DataRoot $DataRoot -Port $HttpPort -FastcgiPort $FastcgiPort -Mode lan
if ($LASTEXITCODE -ne 0) { throw "Nginx configuration failed (exit $LASTEXITCODE)" }

function Get-NonLoopbackIPv4 {
    $route = Get-NetRoute -DestinationPrefix "0.0.0.0/0" -ErrorAction SilentlyContinue |
        Sort-Object -Property RouteMetric, ifIndex | Select-Object -First 1
    $ip = $null
    if ($null -ne $route) {
        $ip = Get-NetIPAddress -InterfaceIndex $route.InterfaceIndex -AddressFamily IPv4 -ErrorAction SilentlyContinue |
            Where-Object { $_.IPAddress -notmatch '^(127\.|169\.254\.|0\.)' } |
            Sort-Object -Property SkipAsSource, PrefixLength -Descending |
            Select-Object -First 1 -ExpandProperty IPAddress
    }
    if (-not $ip) {
        $ip = Get-NetIPAddress -AddressFamily IPv4 -ErrorAction SilentlyContinue |
            Where-Object { $_.IPAddress -notmatch '^(127\.|169\.254\.|0\.)' } |
            Sort-Object -Property SkipAsSource, PrefixLength -Descending |
            Select-Object -First 1 -ExpandProperty IPAddress
    }
    return [string]$ip
}

function Get-ConfiguredLanIp {
    foreach ($name in @("server.json", "installation.json")) {
        $path = Join-Path $DataRoot ("config\" + $name)
        if (-not (Test-Path -LiteralPath $path)) { continue }
        try {
            $cfg = Get-Content -LiteralPath $path -Raw | ConvertFrom-Json
            $candidate = ""
            if ($cfg.lanIp) { $candidate = [string]$cfg.lanIp }
            elseif ($cfg.lanUrl) {
                $uri = [Uri]([string]$cfg.lanUrl)
                $candidate = $uri.Host
            }
            if ($candidate -match '^\d{1,3}(\.\d{1,3}){3}$' -and $candidate -notmatch '^(127\.|169\.254\.|0\.)') {
                return $candidate
            }
        } catch { }
    }
    return ""
}

function Invoke-HttpStatus([string]$Url, [int]$TimeoutSec = 5) {
    try {
        $r = Invoke-WebRequest -UseBasicParsing -Uri $Url -TimeoutSec $TimeoutSec
        return [int]$r.StatusCode
    } catch {
        if ($_.Exception.Response -and $_.Exception.Response.StatusCode) {
            return [int]$_.Exception.Response.StatusCode
        }
        return 0
    }
}

function Wait-Http200([string]$Url, [int]$Attempts = 40) {
    for ($i = 0; $i -lt $Attempts; $i++) {
        if ((Invoke-HttpStatus $Url 2) -eq 200) { return $true }
        Start-Sleep -Milliseconds 250
    }
    return $false
}

$FirewallScript = Join-Path $InstallRoot "server\scripts\configure-firewall.ps1"
if (-not (Test-Path $FirewallScript)) {
    $FirewallScript = Join-Path $OfflineRoot "scripts\configure-firewall.ps1"
}
if (-not (Test-Path $FirewallScript)) {
    $FirewallScript = Join-Path (Split-Path -Parent $Source) "scripts\configure-firewall.ps1"
}
$firewall = [ordered]@{ ok = $false; error = "configure-firewall.ps1 not found"; ruleName = "Lishoufu HTTP $HttpPort" }
if (-not $SkipStart -and (Test-Path $FirewallScript)) {
    try {
        $fwOut = & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $FirewallScript -Port $HttpPort -Json
        $fwExit = $LASTEXITCODE
        $fwLine = @($fwOut) | Where-Object { $_ -match '^FIREWALL_(OK|FAIL) ' } | Select-Object -Last 1
        if ($fwLine) {
            $firewall = ($fwLine.Substring($fwLine.IndexOf('{'))) | ConvertFrom-Json
        }
        $firewall | Add-Member -NotePropertyName exit -NotePropertyValue $fwExit -Force
    } catch {
        $firewall.error = $_.Exception.Message
    }
}

$report = @()
foreach ($id in $services) {
    $exe = Join-Path $Target "$id.exe"
    & $exe install
    if ($LASTEXITCODE -ne 0) { throw "WinSW install failed: $id (exit $LASTEXITCODE)" }
    $report += [ordered]@{ service = $id; installExit = $LASTEXITCODE; startExit = $null; status = "Installed" }
}
if (-not $SkipStart) {
    $index = 0
    foreach ($id in $services) {
        $exe = Join-Path $Target "$id.exe"
        & $exe start
        $startExit = $LASTEXITCODE
        if ($startExit -ne 0) { throw "WinSW start failed: $id (exit $startExit)" }
        $status = $null
        for ($i = 0; $i -lt 60; $i++) {
            Start-Sleep -Milliseconds 500
            $svc = Get-Service -Name $id -ErrorAction SilentlyContinue
            if ($svc -and $svc.Status -eq "Running") { $status = "Running"; break }
            $status = if ($svc) { [string]$svc.Status } else { "Missing" }
        }
        if ($status -ne "Running") {
            throw "Service $id did not reach Running (last=$status); see C:\ProgramData\Lishoufu\data\logs\services"
        }
        $report[$index].startExit = $startExit
        $report[$index].status = $status
        $index++
    }

    $health = [ordered]@{
        ok = $false
        localUrl = "http://127.0.0.1:$HttpPort/"
        lanIp = ""
        lanUrl = ""
        listenAddresses = @()
        localHttp = [ordered]@{}
        lanHttp = [ordered]@{}
        firewall = $firewall
        warnings = @()
        reasons = @()
    }
    try {
        $health.mysql3306 = (Test-NetConnection -ComputerName 127.0.0.1 -Port 3306 -WarningAction SilentlyContinue).TcpTestSucceeded
        $health.php9000 = (Test-NetConnection -ComputerName 127.0.0.1 -Port 9000 -WarningAction SilentlyContinue).TcpTestSucceeded
        $health.web8081 = (Test-NetConnection -ComputerName 127.0.0.1 -Port $HttpPort -WarningAction SilentlyContinue).TcpTestSucceeded
        $health.config8082 = (Test-NetConnection -ComputerName 127.0.0.1 -Port 8082 -WarningAction SilentlyContinue).TcpTestSucceeded
        if ($health.config8082) {
            $r = Invoke-WebRequest -UseBasicParsing -Uri "http://127.0.0.1:8082/health" -TimeoutSec 10
            $health.configHttpStatus = [int]$r.StatusCode
            $health.configHttpBody = [string]$r.Content
        }

        $health.wsPing = Wait-Http200 "http://127.0.0.1:$HttpPort/index.php?r=tblgoods/ping" 60
        $health.listenAddresses = @(Get-NetTCPConnection -State Listen -LocalPort $HttpPort -ErrorAction SilentlyContinue |
            Select-Object -ExpandProperty LocalAddress -Unique)
        $listeningOnAll = $health.listenAddresses -contains "0.0.0.0" -or $health.listenAddresses -contains "::"

        $lanIp = Get-ConfiguredLanIp
        if ($lanIp -eq "") { $lanIp = Get-NonLoopbackIPv4 }
        if ($lanIp -match '^\d{1,3}(\.\d{1,3}){3}$' -and $lanIp -notmatch '^(127\.|169\.254\.|0\.)') {
            $health.lanIp = $lanIp
            $health.lanUrl = "http://$lanIp`:$HttpPort/"
        }

        $localPaths = [ordered]@{
            h5 = "/"
            boss = "/boss/"
            kds = "/kds/"
            waiter = "/waiter/"
            ping = "/index.php?r=tblgoods/ping"
        }
        foreach ($name in $localPaths.Keys) {
            $health.localHttp[$name] = Invoke-HttpStatus ("http://127.0.0.1:$HttpPort" + $localPaths[$name]) 8
        }
        if ($health.lanUrl -ne "") {
            foreach ($name in $localPaths.Keys) {
                $health.lanHttp[$name] = Invoke-HttpStatus ($health.lanUrl.TrimEnd('/') + $localPaths[$name]) 8
            }
        }

        $health.networkProfiles = @(Get-NetConnectionProfile -ErrorAction SilentlyContinue |
            Select-Object -ExpandProperty NetworkCategory -Unique | ForEach-Object { [string]$_ })
        $lanPolicy = Get-LanNetworkPolicy -NetworkProfiles $health.networkProfiles `
            -Firewall $health.firewall -LanHttpStatus ([int]$health.lanHttp.h5) -LanUrl $health.lanUrl
        $health.publicNetwork = [bool]$lanPolicy.publicOnly
        $health.warnings += @($lanPolicy.warnings)

        if (-not $health.mysql3306) { $health.reasons += "MySQL 127.0.0.1:3306 is not listening" }
        if (-not $health.php9000) { $health.reasons += "PHP-CGI 127.0.0.1:9000 is not listening" }
        if (-not $health.web8081) { $health.reasons += "nginx is not listening on port $HttpPort" }
        if (-not $health.config8082) { $health.reasons += "config service 127.0.0.1:8082 is not listening" }
        if ($health.configHttpStatus -ne 200) { $health.reasons += "config service /health did not return HTTP 200" }
        if (-not $health.wsPing) { $health.reasons += "local /index.php?r=tblgoods/ping did not return HTTP 200" }
        if (-not $listeningOnAll) { $health.reasons += "nginx is not listening on 0.0.0.0:$HttpPort (saw: $($health.listenAddresses -join ','))" }
        if ($health.lanIp -eq "") { $health.reasons += "no valid non-loopback IPv4 address was detected" }
        if (-not [bool]$health.firewall.ok) { $health.reasons += ("firewall rule missing or invalid: " + [string]$health.firewall.error) }
        foreach ($name in $localPaths.Keys) {
            if ([int]$health.localHttp[$name] -ne 200) {
                $health.reasons += "local URL $name returned HTTP $($health.localHttp[$name])"
            }
            if ($health.lanUrl -ne "" -and [int]$health.lanHttp[$name] -ne 200) {
                $health.reasons += "LAN URL $name returned HTTP $($health.lanHttp[$name])"
            }
        }
        $health.reasons += @($lanPolicy.reasons)
        $health.ok = ($health.reasons.Count -eq 0)
    } catch {
        $health.error = $_.Exception.Message
        if ($health.reasons -isnot [array]) { $health.reasons = @() }
        $health.reasons += ("health check exception: " + $_.Exception.Message)
        $health.ok = $false
    }
    $report += [ordered]@{ health = $health }
    [System.IO.File]::WriteAllText($reportPath,
        ($report | ConvertTo-Json -Depth 8), (New-Object System.Text.UTF8Encoding($false)))
    if (-not $health.ok) {
        throw "Service health check failed: $($health.reasons -join '; ')"
    }

    # DHCP can hand out a different address after a reboot. Register a SYSTEM
    # startup task that waits for MySQL and updates server.json/installation.json/
    # offline.env/h5_order_url before the shop scans a stale table QR code.
    $SyncScript = Join-Path $InstallRoot "server\scripts\sync-lan-url.ps1"
    if (-not (Test-Path $SyncScript)) {
        $SyncScript = Join-Path (Split-Path -Parent $PSScriptRoot) "scripts\sync-lan-url.ps1"
    }
    if (-not (Test-Path $SyncScript)) {
        $SyncScript = Join-Path $OfflineRoot "scripts\sync-lan-url.ps1"
    }
    $lanTask = [ordered]@{ ok = $false; taskName = "LishoufuLanUrlSync"; error = "sync-lan-url.ps1 not found" }
    if (Test-Path $SyncScript) {
        $taskAction = "powershell.exe -NoProfile -ExecutionPolicy Bypass -File `"$SyncScript`" -InstallRoot `"$InstallRoot`" -DataRoot `"$DataRoot`""
        $taskOut = & schtasks.exe /create /tn "LishoufuLanUrlSync" /tr $taskAction /sc onstart /delay 0002:00 /ru SYSTEM /rl HIGHEST /f 2>&1
        $taskExit = $LASTEXITCODE
        $lanTask.ok = ($taskExit -eq 0)
        $lanTask.exit = $taskExit
        $lanTask.output = (@($taskOut) -join "`n").Trim()
        if (-not $lanTask.ok) { $lanTask.error = $lanTask.output }
    }
    $report += [ordered]@{ lanUrlSyncTask = $lanTask }
    [System.IO.File]::WriteAllText($reportPath,
        ($report | ConvertTo-Json -Depth 8), (New-Object System.Text.UTF8Encoding($false)))
    if (-not $lanTask.ok) {
        throw "LAN URL startup task registration failed: $($lanTask.error)"
    }
}

[System.IO.File]::WriteAllText($reportPath,
    ($report | ConvertTo-Json -Depth 8), (New-Object System.Text.UTF8Encoding($false)))

# Daily 03:30 encrypted backup (OFF-06). Registration is part of installation:
# an installed store without a backup task fails the installer instead of
# silently running without backups. -SkipStart is a lab/test switch and does
# not touch the machine's task scheduler.
if (-not $SkipStart) {
    $ScheduleScript = Join-Path $InstallRoot "server\scripts\backup-schedule.ps1"
    if (-not (Test-Path -LiteralPath $ScheduleScript)) {
        $ScheduleScript = Join-Path (Split-Path -Parent $PSScriptRoot) "scripts\backup-schedule.ps1"
    }
    if (-not (Test-Path -LiteralPath $ScheduleScript)) {
        $ScheduleScript = Join-Path (Split-Path -Parent $Source) "scripts\backup-schedule.ps1"
    }
    if (-not (Test-Path -LiteralPath $ScheduleScript)) { throw "backup-schedule.ps1 not found; scheduled backup cannot be registered" }
    $schedule = & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $ScheduleScript `
        -Action Register -InstallRoot $InstallRoot -DataRoot $DataRoot -Json
    $scheduleExit = $LASTEXITCODE
    $report += [ordered]@{ backupSchedule = [ordered]@{ exit = $scheduleExit; output = ($schedule -join "`n") } }
    [System.IO.File]::WriteAllText($reportPath,
        ($report | ConvertTo-Json -Depth 8), (New-Object System.Text.UTF8Encoding($false)))
    if ($scheduleExit -ne 0) { throw "Daily backup task registration failed (exit $scheduleExit): $schedule" }
}
[System.IO.File]::WriteAllText($reportPath,
    ($report | ConvertTo-Json -Depth 8), (New-Object System.Text.UTF8Encoding($false)))
Write-Host "OFF-02_SERVICES_INSTALLED target=$Target"
