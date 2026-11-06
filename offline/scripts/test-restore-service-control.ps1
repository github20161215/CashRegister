<#
.SYNOPSIS
OFF-06 restore service-control wrapper test.

Uses a fake service helper and fake restore core so the real wrapper
(restore-with-services.ps1) can be exercised without installed Windows
services:
  * exclusive restore-control.lock: two wrappers, one loser;
  * loser must not restart services or delete the winner's flag;
  * all four services stop/verify before the core and restart by original state;
  * a service that will not stop aborts the restore;
  * restart failure keeps maintenance.flag with restartFailed details;
  * maintenance.flag blocks scheduled/manual/retention and backup-instance.php.

The restore core's exact Stopped/Missing gate is covered in the restore matrix.
#>
param(
    [string]$OutDir = "",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$Stage = ""
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-06-2026-11-01/service-control" }
if ($Stage -eq "") { $Stage = Join-Path $RepoRoot "offline/staging" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $Stage "server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $Stage "server/php/php.ini" }
$Wrapper = Join-Path $RepoRoot "offline/scripts/restore-with-services.ps1"
$BackupScript = Join-Path $RepoRoot "offline/scripts/backup-instance.php"
$RetentionScript = Join-Path $RepoRoot "offline/scripts/backup-retention.php"
$ScheduledScript = Join-Path $RepoRoot "offline/scripts/backup-scheduled.ps1"

$Root = Join-Path $OutDir "programdata"
$StateFile = Join-Path $OutDir "services.json"
$Marker = Join-Path $OutDir "core-marker.json"
$StartedMarker = Join-Path $OutDir "core-started.txt"
$Helper = Join-Path $OutDir "fake-service-helper.ps1"
$FakeCore = Join-Path $OutDir "fake-restore.php"
$FlagPath = Join-Path $Root "backups/maintenance.flag"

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
function Read-Json([string]$Path) {
    return [IO.File]::ReadAllText($Path, [Text.Encoding]::UTF8) | ConvertFrom-Json
}
function Set-ServiceStates([hashtable]$States) {
    Write-Utf8 $StateFile (($States | ConvertTo-Json -Compress) + "`n")
}
function Get-ServiceStates {
    return Read-Json $StateFile
}
function Wait-Until([scriptblock]$Condition, [int]$TimeoutMs = 15000) {
    $deadline = (Get-Date).AddMilliseconds($TimeoutMs)
    while ((Get-Date) -lt $deadline) {
        if (& $Condition) { return $true }
        Start-Sleep -Milliseconds 150
    }
    return $false
}
function Invoke-Php([string[]]$Arguments) {
    $line = "-c `"$PhpIni`" `"$BackupScript`" " + ($Arguments -join " ")
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $PhpExe; $psi.Arguments = $line; $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out.Trim(); Stderr = $err.Trim(); Text = (($out + $err).Trim()) }
}
function Invoke-PhpScript([string]$ScriptPath, [string[]]$Arguments) {
    $line = "-c `"$PhpIni`" `"$ScriptPath`" " + ($Arguments -join " ")
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $PhpExe; $psi.Arguments = $line; $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out.Trim(); Stderr = $err.Trim(); Text = (($out + $err).Trim()) }
}
function Invoke-PsScript([string]$ScriptPath, [string[]]$Arguments) {
    $line = "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$ScriptPath`" " + ($Arguments -join " ")
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = "powershell.exe"; $psi.Arguments = $line; $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out.Trim(); Stderr = $err.Trim(); Text = (($out + $err).Trim()) }
}
function Get-WrapperLine {
    return "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$Wrapper`" -InstallRoot `"$Stage`" " +
        "-DataRoot `"$Root`" -ServiceHelper `"$Helper`" -ServiceTimeoutSeconds 2 -RestoreScript `"$FakeCore`" " +
        "-PhpExe `"$PhpExe`" -PhpIni `"$PhpIni`" -Json"
}
function Invoke-Wrapper([hashtable]$Environment = @{}) {
    $saved = @{}
    foreach ($key in $Environment.Keys) {
        $saved[$key] = [Environment]::GetEnvironmentVariable($key, "Process")
        [Environment]::SetEnvironmentVariable($key, [string]$Environment[$key], "Process")
    }
    try {
        $psi = New-Object System.Diagnostics.ProcessStartInfo
        $psi.FileName = "powershell.exe"; $psi.Arguments = (Get-WrapperLine); $psi.UseShellExecute = $false
        $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
        $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
        $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
        $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
        return [pscustomobject]@{ ExitCode = $code; Stdout = $out.Trim(); Stderr = $err.Trim(); Text = (($out + $err).Trim()) }
    } finally {
        foreach ($key in $saved.Keys) { [Environment]::SetEnvironmentVariable($key, $saved[$key], "Process") }
    }
}
function Start-Wrapper([string]$OutFile, [string]$ErrFile) {
    return Start-Process -FilePath "powershell.exe" -ArgumentList (Get-WrapperLine) -PassThru -WindowStyle Hidden `
        -RedirectStandardOutput $OutFile -RedirectStandardError $ErrFile
}

foreach ($required in @($PhpExe, $PhpIni, $Wrapper, $BackupScript, $RetentionScript, $ScheduledScript)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
if (Test-Path -LiteralPath $OutDir) { Remove-Item -LiteralPath $OutDir -Recurse -Force -ErrorAction SilentlyContinue }
New-Item -ItemType Directory -Force -Path $OutDir, (Join-Path $Root "backups") | Out-Null

$helperCode = @'
param([string]$Action, [string]$Name)
$path = $env:FAKE_SERVICE_STATE_FILE
if (-not (Test-Path -LiteralPath $path)) { throw "state file missing: $path" }
$state = [IO.File]::ReadAllText($path, [Text.Encoding]::UTF8) | ConvertFrom-Json
$prop = $state.PSObject.Properties[$Name]
if ($null -eq $prop) { $state | Add-Member -NotePropertyName $Name -NotePropertyValue "Missing" -Force; $prop = $state.PSObject.Properties[$Name] }
switch ($Action) {
    "State" {
        [pscustomobject]@{ name = $Name; status = [string]$prop.Value } | ConvertTo-Json -Compress
        exit 0
    }
    "Stop" {
        if ($env:FAKE_STUCK_SERVICE -ne $Name) { $prop.Value = "Stopped" }
        [IO.File]::WriteAllText($path, ($state | ConvertTo-Json -Compress), (New-Object System.Text.UTF8Encoding($false)))
        [pscustomobject]@{ name = $Name; status = [string]$prop.Value } | ConvertTo-Json -Compress
        exit 0
    }
    "Start" {
        if ($env:FAKE_STUCK_START_SERVICE -eq $Name) { $prop.Value = "StartPending" }
        else { $prop.Value = "Running" }
        [IO.File]::WriteAllText($path, ($state | ConvertTo-Json -Compress), (New-Object System.Text.UTF8Encoding($false)))
        [pscustomobject]@{ name = $Name; status = [string]$prop.Value } | ConvertTo-Json -Compress
        exit 0
    }
    default { throw "unknown action: $Action" }
}
'@
Write-Utf8 $Helper ($helperCode + "`n")

$coreCode = @'
<?php
$started = getenv('FAKE_CORE_STARTED_FILE');
if (is_string($started) && $started !== '') {
    @file_put_contents($started, "started\n");
}
$sleepMs = (int)(getenv('FAKE_CORE_SLEEP_MS') ?: 0);
if ($sleepMs > 0) { usleep($sleepMs * 1000); }
$state = json_decode((string)@file_get_contents((string)getenv('FAKE_SERVICE_STATE_FILE')), true);
$data = [
    'fakeCore' => true,
    'states' => $state,
    'maintenanceFlag' => is_file((string)getenv('FAKE_FLAG_PATH')),
];
@file_put_contents((string)getenv('FAKE_CORE_MARKER'), json_encode($data, JSON_PRETTY_PRINT));
$ok = getenv('FAKE_RESTORE_FAIL') !== '1';
echo json_encode(['ok' => $ok, 'fakeCore' => true] + $data), "\n";
exit($ok ? 0 : 2);
'@
Write-Utf8 $FakeCore ($coreCode + "`n")

$env:FAKE_SERVICE_STATE_FILE = $StateFile
$env:FAKE_CORE_MARKER = $Marker
$env:FAKE_FLAG_PATH = $FlagPath
$env:FAKE_CORE_STARTED_FILE = $StartedMarker

# 1. Success: all running -> stopped/verified -> core -> all restarted.
Set-ServiceStates @{ LishoufuWeb = "Running"; LishoufuPHP = "Running"; LishoufuPrintWorker = "Running"; LishoufuSvc = "Running" }
Remove-Item -LiteralPath $Marker -Force -ErrorAction SilentlyContinue
$ok = Invoke-Wrapper
Write-Utf8 (Join-Path $OutDir "success.out.txt") $ok.Text
Assert-True "restore-wrapper-success-exit" ($ok.ExitCode -eq 0) "exit=$($ok.ExitCode) out=$($ok.Text)"
$marker = Read-Json $Marker
Assert-True "restore-core-saw-stopped" (@($marker.states.PSObject.Properties.Value) -notcontains "Running") "states=$($marker.states | ConvertTo-Json -Compress)"
Assert-True "restore-core-saw-flag" ([bool]$marker.maintenanceFlag) "core did not see maintenance.flag"
$after = Get-ServiceStates
Assert-True "restore-success-services-running" ($after.LishoufuWeb -eq "Running" -and $after.LishoufuPHP -eq "Running" -and
    $after.LishoufuPrintWorker -eq "Running" -and $after.LishoufuSvc -eq "Running") "after=$($after | ConvertTo-Json -Compress)"
Assert-True "restore-success-flag-removed" (-not (Test-Path -LiteralPath $FlagPath)) "flag remains"

# 2. Core failure: services must be restored and the flag cleared.
Set-ServiceStates @{ LishoufuWeb = "Running"; LishoufuPHP = "Running"; LishoufuPrintWorker = "Running"; LishoufuSvc = "Running" }
Remove-Item -LiteralPath $Marker -Force -ErrorAction SilentlyContinue
$fail = Invoke-Wrapper @{ FAKE_RESTORE_FAIL = "1" }
Write-Utf8 (Join-Path $OutDir "failure.out.txt") $fail.Text
Assert-True "restore-wrapper-failure-exit" ($fail.ExitCode -eq 2) "exit=$($fail.ExitCode) out=$($fail.Text)"
$afterFail = Get-ServiceStates
Assert-True "restore-failure-services-running" ($afterFail.LishoufuWeb -eq "Running" -and $afterFail.LishoufuPHP -eq "Running" -and
    $afterFail.LishoufuPrintWorker -eq "Running" -and $afterFail.LishoufuSvc -eq "Running") "after=$($afterFail | ConvertTo-Json -Compress)"
Assert-True "restore-failure-flag-removed" (-not (Test-Path -LiteralPath $FlagPath)) "flag remains"

# 3. A service that will not stop aborts before the core; the rest restart.
Set-ServiceStates @{ LishoufuWeb = "Running"; LishoufuPHP = "Running"; LishoufuPrintWorker = "Running"; LishoufuSvc = "Running" }
Remove-Item -LiteralPath $Marker -Force -ErrorAction SilentlyContinue
$stuck = Invoke-Wrapper @{ FAKE_STUCK_SERVICE = "LishoufuWeb" }
Write-Utf8 (Join-Path $OutDir "stuck.out.txt") $stuck.Text
Assert-True "restore-wrapper-stuck-exit" ($stuck.ExitCode -eq 2 -and $stuck.Text -match "did not reach Stopped") "exit=$($stuck.ExitCode) out=$($stuck.Text)"
Assert-True "restore-stuck-core-not-run" (-not (Test-Path -LiteralPath $Marker)) "core ran despite online service"
$afterStuck = Get-ServiceStates
Assert-True "restore-stuck-services-restored" ($afterStuck.LishoufuWeb -eq "Running" -and $afterStuck.LishoufuPHP -eq "Running" -and
    $afterStuck.LishoufuPrintWorker -eq "Running" -and $afterStuck.LishoufuSvc -eq "Running") "after=$($afterStuck | ConvertTo-Json -Compress)"
Assert-True "restore-stuck-flag-removed" (-not (Test-Path -LiteralPath $FlagPath)) "flag remains"

# 4. A service originally stopped stays stopped after success.
Set-ServiceStates @{ LishoufuWeb = "Running"; LishoufuPHP = "Running"; LishoufuPrintWorker = "Stopped"; LishoufuSvc = "Running" }
Remove-Item -LiteralPath $Marker -Force -ErrorAction SilentlyContinue
$partial = Invoke-Wrapper
Write-Utf8 (Join-Path $OutDir "partial.out.txt") $partial.Text
Assert-True "restore-partial-exit" ($partial.ExitCode -eq 0) "exit=$($partial.ExitCode) out=$($partial.Text)"
$afterPartial = Get-ServiceStates
Assert-True "restore-partial-original-states" ($afterPartial.LishoufuWeb -eq "Running" -and $afterPartial.LishoufuPHP -eq "Running" -and
    $afterPartial.LishoufuPrintWorker -eq "Stopped" -and $afterPartial.LishoufuSvc -eq "Running") "after=$($afterPartial | ConvertTo-Json -Compress)"

# 5. Concurrency: the first wrapper holds the control lock and blocks in the
# core; the second must fail immediately without touching services or the flag.
Set-ServiceStates @{ LishoufuWeb = "Running"; LishoufuPHP = "Running"; LishoufuPrintWorker = "Running"; LishoufuSvc = "Running" }
Remove-Item -LiteralPath $Marker, $StartedMarker, $FlagPath -Force -ErrorAction SilentlyContinue
$env:FAKE_CORE_SLEEP_MS = "3500"
$firstOut = Join-Path $OutDir "concurrent-first.out.txt"
$firstErr = Join-Path $OutDir "concurrent-first.err.txt"
$first = Start-Wrapper $firstOut $firstErr
try {
    $coreStarted = Wait-Until { (Test-Path -LiteralPath $StartedMarker) -and (Test-Path -LiteralPath $FlagPath) } 60000
    Assert-True "restore-concurrent-core-started" $coreStarted "first wrapper never reached the core"
    $winnerFlag = Read-Json $FlagPath
    $winnerToken = [string]$winnerFlag.token
    $second = Invoke-Wrapper
    Write-Utf8 (Join-Path $OutDir "concurrent-second.out.txt") $second.Text
    Assert-True "restore-concurrent-loser-rejected" ($second.ExitCode -eq 2 -and $second.Text -match "RESTORE_CONTROL_BUSY") "exit=$($second.ExitCode) out=$($second.Text)"
    $during = Get-ServiceStates
    Assert-True "restore-concurrent-loser-did-not-restart" (@($during.PSObject.Properties.Value) -notcontains "Running") "states=$($during | ConvertTo-Json -Compress)"
    $winnerFlagAfter = Read-Json $FlagPath
    Assert-True "restore-concurrent-loser-kept-flag" ((Test-Path -LiteralPath $FlagPath) -and
        [string]$winnerFlagAfter.token -eq $winnerToken) "flag removed/replaced by loser"
    $exited = $first.WaitForExit(30000)
    $firstCode = if ($first.HasExited) { [int]$first.ExitCode } else { -1 }
    Assert-True "restore-concurrent-winner-exit" ($exited -and $firstCode -eq 0) "exited=$exited code=$firstCode"
    $afterConcurrent = Get-ServiceStates
    Assert-True "restore-concurrent-winner-restored" ($afterConcurrent.LishoufuWeb -eq "Running" -and $afterConcurrent.LishoufuPHP -eq "Running" -and
        $afterConcurrent.LishoufuPrintWorker -eq "Running" -and $afterConcurrent.LishoufuSvc -eq "Running") "after=$($afterConcurrent | ConvertTo-Json -Compress)"
    Assert-True "restore-concurrent-winner-flag-removed" (-not (Test-Path -LiteralPath $FlagPath)) "flag remains after winner"
} finally {
    Remove-Item Env:FAKE_CORE_SLEEP_MS -ErrorAction SilentlyContinue
    if ($first -and -not $first.HasExited) { Stop-Process -Id $first.Id -Force -ErrorAction SilentlyContinue }
}

# 6. Restart failure keeps the flag with details; it is not deleted.
Set-ServiceStates @{ LishoufuWeb = "Running"; LishoufuPHP = "Running"; LishoufuPrintWorker = "Running"; LishoufuSvc = "Running" }
Remove-Item -LiteralPath $Marker, $FlagPath -Force -ErrorAction SilentlyContinue
$restartFail = Invoke-Wrapper @{ FAKE_STUCK_START_SERVICE = "LishoufuWeb" }
Write-Utf8 (Join-Path $OutDir "restart-failure.out.txt") $restartFail.Text
Assert-True "restore-restart-failure-exit" ($restartFail.ExitCode -eq 2) "exit=$($restartFail.ExitCode) out=$($restartFail.Text)"
$failedFlag = Read-Json $FlagPath
Assert-True "restore-restart-failure-flag-kept" ((Test-Path -LiteralPath $FlagPath) -and [bool]$failedFlag.restartFailed) "flag missing or restartFailed absent"
Assert-True "restore-restart-failure-details" (@($failedFlag.restartErrors).Count -ge 1 -and
    (@($failedFlag.restartErrors) -join " ") -match "LishoufuWeb" -and @($failedFlag.originallyRunning).Count -eq 4 -and
    [string]$failedFlag.servicesBefore.LishoufuWeb -eq "Running" -and [string]$failedFlag.servicesAfterRestart.LishoufuWeb -eq "StartPending") "flag=$($failedFlag | ConvertTo-Json -Compress)"
Assert-True "restore-restart-failure-token" ([string]$failedFlag.token -ne "") "token missing"

# 7. maintenance.flag blocks scheduled/manual/retention and backup-instance.
$dailyDir = Join-Path $Root "backups/daily"
$dailyBefore = @(Get-ChildItem -LiteralPath $dailyDir -File -ErrorAction SilentlyContinue).Count
$scheduledBlocked = Invoke-PsScript $ScheduledScript @("-InstallRoot", "`"$Stage`"", "-DataRoot", "`"$Root`"", "-Trigger", "scheduled", "-Json")
Assert-True "maintenance-blocks-scheduled" ($scheduledBlocked.ExitCode -eq 2 -and $scheduledBlocked.Text -match "maintenance.flag") "exit=$($scheduledBlocked.ExitCode) out=$($scheduledBlocked.Text)"
$manualBlocked = Invoke-PsScript $ScheduledScript @("-InstallRoot", "`"$Stage`"", "-DataRoot", "`"$Root`"", "-Trigger", "manual", "-Json")
Assert-True "maintenance-blocks-manual" ($manualBlocked.ExitCode -eq 2 -and $manualBlocked.Text -match "maintenance.flag") "exit=$($manualBlocked.ExitCode) out=$($manualBlocked.Text)"
$retentionBlocked = Invoke-PhpScript $RetentionScript @("--data-root=`"$Root`"", "--json")
Assert-True "maintenance-blocks-retention" ($retentionBlocked.ExitCode -eq 2 -and $retentionBlocked.Text -match "maintenance.flag") "exit=$($retentionBlocked.ExitCode) out=$($retentionBlocked.Text)"
$backupBlocked = Invoke-Php @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--json")
Assert-True "maintenance-blocks-backup-core" ($backupBlocked.ExitCode -eq 2 -and $backupBlocked.Text -match "maintenance.flag") "exit=$($backupBlocked.ExitCode) out=$($backupBlocked.Text)"
Assert-True "maintenance-no-daily-container" (@(Get-ChildItem -LiteralPath $dailyDir -File -ErrorAction SilentlyContinue).Count -eq $dailyBefore) "daily container created during maintenance"

# 8. A stale flag is rejected without replacing it or touching services.
$stale = Invoke-Wrapper
Write-Utf8 (Join-Path $OutDir "stale-flag.out.txt") $stale.Text
Assert-True "restore-stale-flag-rejected" ($stale.ExitCode -ne 0 -and $stale.Text -match "maintenance.flag already exists") "exit=$($stale.ExitCode) out=$($stale.Text)"
Assert-True "restore-stale-flag-not-replaced" ((Test-Path -LiteralPath $FlagPath) -and [string](Read-Json $FlagPath).token -eq [string]$failedFlag.token) "stale flag changed/removed"
$afterStale = Get-ServiceStates
Assert-True "restore-stale-flag-no-service-change" ($afterStale.LishoufuWeb -eq "StartPending" -or $afterStale.LishoufuWeb -eq "Running") "after=$($afterStale | ConvertTo-Json -Compress)"
Remove-Item -LiteralPath $FlagPath -Force -ErrorAction SilentlyContinue

Remove-Item Env:FAKE_SERVICE_STATE_FILE, Env:FAKE_CORE_MARKER, Env:FAKE_FLAG_PATH, Env:FAKE_CORE_STARTED_FILE -ErrorAction SilentlyContinue
Remove-Item -LiteralPath $Root -Recurse -Force -ErrorAction SilentlyContinue

$report = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    checks = $results.Count
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "service-control-results.json") ((ConvertTo-Json -InputObject $report -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("OFF-06_SERVICE_CONTROL_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-06_SERVICE_CONTROL_PASS $OutDir ($($results.Count) checks)"
exit 0
