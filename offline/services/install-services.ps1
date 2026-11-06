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
$WinSW = Join-Path $PSScriptRoot "WinSW.NET461.exe"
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

# Render nginx.conf and choose the initial 127.0.0.1-only listener before the
# LishoufuWeb service starts. LAN exposure stays switched off until OFF-09.
$ConfigureScript = Join-Path $InstallRoot "server\scripts\configure-nginx.ps1"
if (-not (Test-Path $ConfigureScript)) {
    $ConfigureScript = Join-Path $OfflineRoot "scripts\configure-nginx.ps1"
}
if (-not (Test-Path $ConfigureScript)) {
    $ConfigureScript = Join-Path (Split-Path -Parent $Source) "scripts\configure-nginx.ps1"
}
if (-not (Test-Path $ConfigureScript)) { throw "configure-nginx.ps1 not found under $InstallRoot, $OfflineRoot or $Source" }
& powershell.exe -NoProfile -ExecutionPolicy Bypass -File $ConfigureScript `
    -InstallRoot $InstallRoot -DataRoot $DataRoot -Port $HttpPort -FastcgiPort $FastcgiPort
if ($LASTEXITCODE -ne 0) { throw "Nginx configuration failed (exit $LASTEXITCODE)" }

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

    $health = [ordered]@{}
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
    } catch {
        $health.error = $_.Exception.Message
    }
    $report += [ordered]@{ health = $health }
    if (-not ($health.mysql3306 -and $health.php9000 -and $health.web8081 -and $health.config8082 -and $health.configHttpStatus -eq 200)) {
        throw "Service health check failed: $($health | ConvertTo-Json -Compress)"
    }
}

$reportPath = Join-Path $Diagnostics "service-start-report.json"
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
