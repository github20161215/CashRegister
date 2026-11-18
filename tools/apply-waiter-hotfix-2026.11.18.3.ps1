param(
    [string]$InstallRoot = 'C:\Lishoufu'
)

$ErrorActionPreference = 'Stop'

$root = [IO.Path]::GetFullPath($InstallRoot)
$waiterDst = Join-Path $root 'web\waiter'
$licenseDst = Join-Path $root 'server\shared\license'
$waiterSrc = Join-Path $PSScriptRoot 'web\waiter'
$routeSrc = Join-Path $PSScriptRoot 'server\shared\license\route-catalog-v1.json'

foreach ($required in @($waiterDst, $licenseDst, $waiterSrc, $routeSrc)) {
    if (-not (Test-Path -LiteralPath $required)) {
        throw "Required path is missing: $required"
    }
}

$backupRoot = Join-Path $env:ProgramData ('Lishoufu\backups\waiter-hotfix-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
$backupWaiter = Join-Path $backupRoot 'waiter'
$backupRoute = Join-Path $backupRoot 'route-catalog-v1.json'
New-Item -ItemType Directory -Force -Path $backupWaiter | Out-Null
Copy-Item -Path (Join-Path $waiterDst '*') -Destination $backupWaiter -Recurse -Force
Copy-Item -LiteralPath (Join-Path $licenseDst 'route-catalog-v1.json') -Destination $backupRoute -Force

$service = Get-Service -Name 'LishoufuWeb' -ErrorAction SilentlyContinue
$wasRunning = $service -and $service.Status -eq 'Running'
if ($wasRunning) {
    Stop-Service -Name 'LishoufuWeb' -Force
    $service.WaitForStatus('Stopped', [TimeSpan]::FromSeconds(30))
}

try {
    Copy-Item -Path (Join-Path $waiterSrc '*') -Destination $waiterDst -Recurse -Force
    Copy-Item -LiteralPath $routeSrc -Destination (Join-Path $licenseDst 'route-catalog-v1.json') -Force
} finally {
    if ($wasRunning) {
        Start-Service -Name 'LishoufuWeb'
        $service.WaitForStatus('Running', [TimeSpan]::FromSeconds(30))
    }
}

Write-Host "HOTFIX_OK backup=$backupRoot"
Write-Host 'Close and reopen the waiter app/browser tab to discard cached JavaScript.'
