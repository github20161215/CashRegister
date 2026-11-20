<#
.SYNOPSIS
Regression for sync-lan-url.ps1 (startup LAN IP change detection).

Uses a temporary DataRoot and a fake updater, so it never touches the real
MySQL database, ProgramData config or scheduled tasks. Validates:
  * unchanged IP exits immediately without invoking the updater;
  * a changed IP invokes update-lan-url for the detected address and reports
    the four endpoint URLs;
  * updater failure exits 2 with a diagnosable reason;
  * -DryRun reports the change without invoking the updater.

Run: powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-sync-lan-url.ps1
#>
param(
    [string]$OutDir = ""
)
$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-lan-sync-2026-11-20" }
$Script = Join-Path $PSScriptRoot "sync-lan-url.ps1"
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
function Invoke-Sync([string[]]$Extra) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = "powershell.exe"
    $psi.Arguments = (@("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", ('"' + $Script + '"'), "-Json") + $Extra) -join " "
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
function Parse-Sync([string]$Text) {
    $line = ($Text -split "`r?`n" | Where-Object { $_ -match '^LAN_URL_SYNC_(OK|FAIL) ' } | Select-Object -Last 1)
    if (-not $line) { return $null }
    try { return ($line.Substring($line.IndexOf('{'))) | ConvertFrom-Json } catch { return $null }
}

if (Test-Path -LiteralPath $OutDir) { Remove-Item -LiteralPath $OutDir -Recurse -Force }
$DataRoot = Join-Path $OutDir "programdata"
$ConfigDir = Join-Path $DataRoot "config"
$LogsDir = Join-Path $DataRoot "data/logs"
New-Item -ItemType Directory -Force -Path $ConfigDir, $LogsDir | Out-Null

$FakeUpdater = Join-Path $OutDir "fake-update.ps1"
Write-Utf8 $FakeUpdater @'
param(
    [Parameter(Mandatory=$true)][string]$InstallRoot,
    [string]$DataRoot = "",
    [string]$LanIp = "",
    [int]$HttpPort = 8081,
    [switch]$Json
)
$marker = Join-Path $DataRoot "update-called.json"
$payload = [ordered]@{ lanIp = $LanIp; httpPort = $HttpPort; installRoot = $InstallRoot }
[IO.File]::WriteAllText($marker, (ConvertTo-Json $payload -Compress), (New-Object System.Text.UTF8Encoding($false)))
if (Test-Path (Join-Path $DataRoot "fail-update")) {
    [Console]::Error.WriteLine("LAN_URL_UPDATE_FAIL fake failure")
    exit 2
}
Write-Output ('LAN_URL_UPDATE_OK ' + (ConvertTo-Json $payload -Compress))
exit 0
'@

# Discover the machine's current LAN address through the script's own dry run.
$probe = Invoke-Sync @("-InstallRoot", ('"' + $RepoRoot + '"'), "-DataRoot", ('"' + $DataRoot + '"'), "-DryRun")
$probeJson = Parse-Sync $probe.Output
Assert-True "sync-probe" ($probe.ExitCode -eq 0 -and $null -ne $probeJson -and [string]$probeJson.currentIp -ne "") "exit=$($probe.ExitCode) out=$($probe.Output)"
$currentIp = [string]$probeJson.currentIp

# Unchanged IP: no updater call.
Write-Utf8 (Join-Path $ConfigDir "server.json") (([ordered]@{
    url = "http://127.0.0.1:8081/"; lanUrl = "http://$currentIp`:8081/"; httpPort = 8081
} | ConvertTo-Json -Compress) + "`n")
$same = Invoke-Sync @("-InstallRoot", ('"' + $RepoRoot + '"'), "-DataRoot", ('"' + $DataRoot + '"'),
    "-UpdateScript", ('"' + $FakeUpdater + '"'), "-SkipMysqlWait")
$sameJson = Parse-Sync $same.Output
Assert-True "sync-unchanged-ok" ($same.ExitCode -eq 0 -and $null -ne $sameJson -and -not [bool]$sameJson.changed) "exit=$($same.ExitCode) out=$($same.Output)"
Assert-True "sync-unchanged-no-update" (-not (Test-Path (Join-Path $DataRoot "update-called.json"))) "updater was called"

# Changed IP: updater receives the detected address.
Write-Utf8 (Join-Path $ConfigDir "server.json") (([ordered]@{
    url = "http://127.0.0.1:8081/"; lanUrl = "http://10.255.255.1:8081/"; httpPort = 8081
} | ConvertTo-Json -Compress) + "`n")
$changed = Invoke-Sync @("-InstallRoot", ('"' + $RepoRoot + '"'), "-DataRoot", ('"' + $DataRoot + '"'),
    "-UpdateScript", ('"' + $FakeUpdater + '"'), "-SkipMysqlWait")
$changedJson = Parse-Sync $changed.Output
$marker = $null
$markerPath = Join-Path $DataRoot "update-called.json"
if (Test-Path $markerPath) { $marker = Get-Content -LiteralPath $markerPath -Raw | ConvertFrom-Json }
Assert-True "sync-changed-ok" ($changed.ExitCode -eq 0 -and $null -ne $changedJson -and [bool]$changedJson.changed) "exit=$($changed.ExitCode) out=$($changed.Output)"
Assert-True "sync-changed-updater-ip" ($null -ne $marker -and [string]$marker.lanIp -eq $currentIp) "marker=$($marker | ConvertTo-Json -Compress)"
Assert-True "sync-changed-four-urls" ($null -ne $changedJson -and $null -ne $changedJson.urls -and
    [string]$changedJson.urls.boss -like "*$currentIp`:8081/boss/" -and
    [string]$changedJson.urls.kds -like "*$currentIp`:8081/kds/" -and
    [string]$changedJson.urls.waiter -like "*$currentIp`:8081/waiter/") "urls=$($changedJson.urls | ConvertTo-Json -Compress)"

# Dry run: report only, no updater call.
Remove-Item -LiteralPath $markerPath -Force
$dry = Invoke-Sync @("-InstallRoot", ('"' + $RepoRoot + '"'), "-DataRoot", ('"' + $DataRoot + '"'),
    "-UpdateScript", ('"' + $FakeUpdater + '"'), "-SkipMysqlWait", "-DryRun")
$dryJson = Parse-Sync $dry.Output
Assert-True "sync-dryrun-ok" ($dry.ExitCode -eq 0 -and [bool]$dryJson.dryRun -and [bool]$dryJson.changed) "exit=$($dry.ExitCode) out=$($dry.Output)"
Assert-True "sync-dryrun-no-update" (-not (Test-Path $markerPath)) "updater was called during dry run"

# Updater failure: exit 2 with a precise reason.
Write-Utf8 (Join-Path $DataRoot "fail-update") "1"
$failed = Invoke-Sync @("-InstallRoot", ('"' + $RepoRoot + '"'), "-DataRoot", ('"' + $DataRoot + '"'),
    "-UpdateScript", ('"' + $FakeUpdater + '"'), "-SkipMysqlWait")
$failedJson = Parse-Sync $failed.Output
Assert-True "sync-updater-failure" ($failed.ExitCode -eq 2 -and $null -ne $failedJson -and -not [bool]$failedJson.ok -and
    [string]$failedJson.reason -eq "update_failed") "exit=$($failed.ExitCode) out=$($failed.Output)"
Remove-Item -LiteralPath (Join-Path $DataRoot "fail-update") -Force

$summary = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    currentIp = $currentIp
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "sync-results.json") ((ConvertTo-Json -InputObject $summary -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("LAN_SYNC_TEST_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "LAN_SYNC_TEST_PASS $OutDir"
