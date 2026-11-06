param(
    [string]$InstallRoot = "C:\Lishoufu"
)

$ErrorActionPreference = "Stop"
$Target = Join-Path $InstallRoot "server\services"

# Remove the daily backup task before the install tree is deleted. Keep
# C:\ProgramData\Lishoufu\backups and its containers untouched.
$ScheduleScript = Join-Path $InstallRoot "server\scripts\backup-schedule.ps1"
if (Test-Path -LiteralPath $ScheduleScript) {
    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $ScheduleScript -Action Unregister -InstallRoot $InstallRoot 2>$null | Out-Null
}

$services = @("LishoufuPrintWorker", "LishoufuSvc", "LishoufuWeb", "LishoufuPHP", "LishoufuMySQL")
foreach ($id in $services) {
    $exe = Join-Path $Target "$id.exe"
    if (Test-Path $exe) {
        & $exe stop 2>$null | Out-Null
        & $exe uninstall 2>$null | Out-Null
    }
}
Write-Host "OFF-02_SERVICES_UNINSTALLED"
