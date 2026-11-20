<#
.SYNOPSIS
Keep the stored LAN address in sync with the machine's current IPv4.

At boot the machine may receive a different DHCP lease. If the stored
server.json / installation.json / offline.env / h5_order_url still point at the
old address, phones scan a dead QR code. This script detects the change and
calls update-lan-url.ps1 to update the database and config files atomically.

install-services.ps1 registers it as a SYSTEM startup task (LishoufuLanUrlSync)
with a two-minute delay; the script also waits for MySQL before updating. It is
safe to run repeatedly: an unchanged address exits immediately.

Exit 0 prints LAN_URL_SYNC_OK <json>; exit 2 prints LAN_URL_SYNC_FAIL <reason>.
-DryRun reports what would happen without changing anything (test hook).
-UpdateScript overrides the updater path for tests.
#>
param(
    [Parameter(Mandatory = $true)][string]$InstallRoot,
    [string]$DataRoot = "C:\ProgramData\Lishoufu",
    [int]$HttpPort = 0,
    [int]$WaitSeconds = 300,
    [string]$UpdateScript = "",
    [switch]$SkipMysqlWait,
    [switch]$DryRun,
    [switch]$Json
)

$ErrorActionPreference = "Stop"
$logDir = Join-Path $DataRoot "data\logs"
$logPath = Join-Path $logDir "lan-url-sync.log"

function Write-SyncLog([string]$Level, [string]$Message) {
    try {
        if (-not (Test-Path -LiteralPath $logDir)) {
            New-Item -ItemType Directory -Force -Path $logDir | Out-Null
        }
        $line = ("{0} {1} {2}`n" -f (Get-Date).ToString("o"), $Level, $Message)
        [IO.File]::AppendAllText($logPath, $line, (New-Object System.Text.UTF8Encoding($false)))
    } catch { }
}

function Emit-Sync([string]$Prefix, [hashtable]$Data) {
    $line = $Prefix + " " + ($Data | ConvertTo-Json -Compress -Depth 8)
    Write-Output $line
}

function Get-DetectedLanIp {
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

function Read-ConfigObject([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return $null }
    try { return (Get-Content -LiteralPath $Path -Raw | ConvertFrom-Json) } catch { return $null }
}

function Get-ConfiguredLan([string]$Path) {
    $cfg = Read-ConfigObject $Path
    if ($null -eq $cfg) { return [pscustomobject]@{ ip = ""; port = 0 } }
    $ip = ""
    if ($cfg.lanIp) { $ip = [string]$cfg.lanIp }
    elseif ($cfg.lanUrl) {
        try { $ip = ([Uri]([string]$cfg.lanUrl)).Host } catch { }
    }
    $port = 0
    if ($cfg.httpPort) { $port = [int]$cfg.httpPort }
    return [pscustomobject]@{ ip = $ip; port = $port }
}

try {
    $InstallRoot = [IO.Path]::GetFullPath($InstallRoot).TrimEnd('\', '/')
    $DataRoot = [IO.Path]::GetFullPath($DataRoot).TrimEnd('\', '/')
    $serverPath = Join-Path $DataRoot "config\server.json"
    $installationPath = Join-Path $DataRoot "config\installation.json"
    $serverCfg = Get-ConfiguredLan $serverPath
    $installationCfg = Get-ConfiguredLan $installationPath
    $configuredIp = if ($serverCfg.ip -ne "") { $serverCfg.ip } else { $installationCfg.ip }
    if ($HttpPort -le 0) {
        $HttpPort = if ($serverCfg.port -gt 0) { $serverCfg.port } elseif ($installationCfg.port -gt 0) { $installationCfg.port } else { 8081 }
    }
    if ($HttpPort -lt 1 -or $HttpPort -gt 65535) { throw "invalid HTTP port: $HttpPort" }

    # A boot-time task may run before DHCP finishes; wait briefly for an address
    # instead of permanently giving up on the first empty probe.
    $ipDeadline = (Get-Date).AddSeconds([Math]::Max(0, $WaitSeconds))
    $currentIp = ""
    do {
        $currentIp = Get-DetectedLanIp
        if ($currentIp -ne "" -and $currentIp -notmatch '^(127\.|169\.254\.|0\.)') { break }
        Start-Sleep -Seconds 2
    } while ((Get-Date) -lt $ipDeadline)
    if ($currentIp -eq "" -or $currentIp -match '^(127\.|169\.254\.|0\.)') {
        $msg = "no valid non-loopback IPv4 address was detected"
        Write-SyncLog "FAIL" $msg
        Emit-Sync "LAN_URL_SYNC_FAIL" @{ ok = $false; reason = "no_lan_ip"; error = $msg; configuredIp = $configuredIp }
        exit 2
    }

    $result = [ordered]@{
        ok = $true
        dryRun = [bool]$DryRun
        configuredIp = $configuredIp
        currentIp = $currentIp
        httpPort = $HttpPort
        lanUrl = "http://$currentIp`:$HttpPort/"
        changed = ($configuredIp -ne $currentIp)
    }
    if ($configuredIp -eq $currentIp) {
        Write-SyncLog "OK" "LAN IP unchanged: $currentIp"
        Emit-Sync "LAN_URL_SYNC_OK" $result
        exit 0
    }

    $result.urls = @{
        h5 = $result.lanUrl
        boss = $result.lanUrl + "boss/"
        kds = $result.lanUrl + "kds/"
        waiter = $result.lanUrl + "waiter/"
        ping = $result.lanUrl + "index.php?r=tblgoods/ping"
    }
    if ($DryRun) {
        Write-SyncLog "DRYRUN" "would update $configuredIp -> $currentIp"
        Emit-Sync "LAN_URL_SYNC_OK" $result
        exit 0
    }

    if ($UpdateScript -eq "") {
        $UpdateScript = Join-Path $InstallRoot "server\scripts\update-lan-url.ps1"
        if (-not (Test-Path -LiteralPath $UpdateScript)) {
            $UpdateScript = Join-Path $PSScriptRoot "update-lan-url.ps1"
        }
    }
    if (-not (Test-Path -LiteralPath $UpdateScript)) {
        throw "update-lan-url.ps1 not found"
    }

    # MySQL is delayed-auto-start; wait for it before touching the DB. If the
    # wait expires we still report a precise, diagnosable reason.
    $deadline = (Get-Date).AddSeconds([Math]::Max(0, $WaitSeconds))
    $mysqlReady = [bool]$SkipMysqlWait
    while (-not $mysqlReady -and (Get-Date) -lt $deadline) {
        if ((Test-NetConnection -ComputerName 127.0.0.1 -Port 3306 -WarningAction SilentlyContinue).TcpTestSucceeded) {
            $mysqlReady = $true
            break
        }
        Start-Sleep -Seconds 2
    }
    if (-not $mysqlReady) {
        $msg = "MySQL 127.0.0.1:3306 was not ready within $WaitSeconds seconds"
        Write-SyncLog "FAIL" $msg
        Emit-Sync "LAN_URL_SYNC_FAIL" @{ ok = $false; reason = "mysql_not_ready"; error = $msg; configuredIp = $configuredIp; currentIp = $currentIp }
        exit 2
    }

    $updateOut = & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $UpdateScript `
        -InstallRoot $InstallRoot -DataRoot $DataRoot -LanIp $currentIp -HttpPort $HttpPort -Json
    $updateExit = $LASTEXITCODE
    $okLine = @($updateOut) | Where-Object { $_ -match '^LAN_URL_UPDATE_OK ' } | Select-Object -Last 1
    if ($updateExit -ne 0 -or -not $okLine) {
        $detail = (@($updateOut) -join "`n").Trim()
        Write-SyncLog "FAIL" ("update failed exit=$updateExit detail=" + $detail)
        Emit-Sync "LAN_URL_SYNC_FAIL" @{
            ok = $false; reason = "update_failed"; exit = $updateExit
            configuredIp = $configuredIp; currentIp = $currentIp; output = $detail
        }
        exit 2
    }

    Write-SyncLog "OK" "updated LAN IP $configuredIp -> $currentIp"
    Emit-Sync "LAN_URL_SYNC_OK" $result
    exit 0
} catch {
    $message = $_.Exception.Message
    Write-SyncLog "FAIL" $message
    Emit-Sync "LAN_URL_SYNC_FAIL" @{ ok = $false; reason = "exception"; error = $message }
    exit 2
}
