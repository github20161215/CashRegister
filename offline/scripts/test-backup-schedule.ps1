<#
.SYNOPSIS
OFF-06 scheduled/manual backup self-test.

Covers:
  * 7-day + 4-week retention, strict file patterns, manual/backup.key untouched;
  * weekly promotion copy;
  * backup-scheduled.ps1 orchestration for scheduled and manual triggers,
    reports/history, failure propagation and report redaction (fake backup
    wrapper, so no database/passphrase is needed);
  * backup-now.ps1 argument forwarding;
  * 03:30 SYSTEM task definition; real registration when elevated.
#>
param(
    [string]$OutDir = "",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$Stage = ""
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-06-2026-11-01/schedule" }
if ($Stage -eq "") { $Stage = Join-Path $RepoRoot "offline/staging" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $Stage "server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $Stage "server/php/php.ini" }
$RetentionScript = Join-Path $RepoRoot "offline/scripts/backup-retention.php"
$ScheduledScript = Join-Path $RepoRoot "offline/scripts/backup-scheduled.ps1"
$ScheduleScript = Join-Path $RepoRoot "offline/scripts/backup-schedule.ps1"
$NowScript = Join-Path $RepoRoot "offline/scripts/backup-now.ps1"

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
function Invoke-Process([string]$Exe, [string]$ArgumentLine, [hashtable]$Environment = @{}) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $Exe; $psi.Arguments = $ArgumentLine; $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    foreach ($key in $Environment.Keys) { $psi.EnvironmentVariables[$key] = [string]$Environment[$key] }
    $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out.Trim(); Stderr = $err.Trim(); Text = (($out + $err).Trim()) }
}
function Invoke-Php([string[]]$Arguments) {
    return Invoke-Process $PhpExe ("-c `"$PhpIni`" `"$RetentionScript`" " + ($Arguments -join " "))
}
function Invoke-PsScript([string]$ScriptPath, [string[]]$Arguments, [hashtable]$Environment = @{}) {
    # powershell.exe -File does not bind "-Name=value"; split it into "-Name"
    # "value" so test calls exercise the same parameter binding as production.
    $converted = New-Object System.Collections.Generic.List[string]
    foreach ($arg in $Arguments) {
        if ($arg -match '^-([A-Za-z][A-Za-z0-9]*)=(.*)$') {
            $converted.Add("-$($Matches[1])")
            $converted.Add($Matches[2])
        } else {
            $converted.Add($arg)
        }
    }
    $line = "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$ScriptPath`" " + (($converted.ToArray()) -join " ")
    return Invoke-Process "powershell.exe" $line $Environment
}
function Remove-TestTree([string]$Path) {
    if (Test-Path -LiteralPath $Path) { Remove-Item -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue }
}
function Test-IsElevated {
    $principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
    return $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

foreach ($required in @($PhpExe, $PhpIni, $RetentionScript, $ScheduledScript, $ScheduleScript, $NowScript)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
Remove-TestTree $OutDir
$Root = Join-Path $OutDir "programdata"
$Daily = Join-Path $Root "backups/daily"
$Weekly = Join-Path $Root "backups/weekly"
$Manual = Join-Path $Root "backups/manual"
$Reports = Join-Path $Root "backups/reports"
$Diagnostics = Join-Path $Root "diagnostics"
New-Item -ItemType Directory -Force -Path $Daily, $Weekly, $Manual, $Reports, $Diagnostics | Out-Null
Write-Utf8 (Join-Path $Root "backups/backup.key") "FAKE-BACKUP-KEY-MUST-NOT-BE-TOUCHED`n"
Write-Utf8 (Join-Path $Manual "keep.txt") "keep-manual`n"
Write-Utf8 (Join-Path $Daily "Lishoufu-backup-evil.lsfbak") "evil`n"
Write-Utf8 (Join-Path $Daily "Other.lsfbak") "other`n"
Write-Utf8 (Join-Path $Daily "Lishoufu-backup-20260101-000000.lsfbak.bak") "bak`n"

for ($day = 1; $day -le 10; $day++) {
    $name = "Lishoufu-backup-202610{0:D2}-033000.lsfbak" -f $day
    Write-Utf8 (Join-Path $Daily $name) ("daily-$day`n")
}
for ($week = 35; $week -le 40; $week++) {
    $name = "Lishoufu-backup-week-2026-W{0:D2}.lsfbak" -f $week
    Write-Utf8 (Join-Path $Weekly $name) ("weekly-$week`n")
}
$todayName = "Lishoufu-backup-" + (Get-Date -Format "yyyyMMdd") + "-033000.lsfbak"
Write-Utf8 (Join-Path $Daily $todayName) "daily-today`n"
$newestDaily = Join-Path $Daily $todayName
$newestHash = (Get-FileHash -Algorithm SHA256 $newestDaily).Hash.ToLowerInvariant()

# 1. Retention: promote current ISO week, keep 7 daily + 4 weekly, prune only
# strict-pattern containers.
$run1 = Invoke-Php @("--data-root=`"$Root`"", "--daily-keep=7", "--weekly-keep=4", "--json")
Write-Utf8 (Join-Path $OutDir "retention-1.out.txt") $run1.Text
Assert-True "retention-exit" ($run1.ExitCode -eq 0) "exit=$($run1.ExitCode) out=$($run1.Text)"
$r1 = $null; try { $r1 = $run1.Stdout | ConvertFrom-Json } catch { }
Assert-True "retention-json" ($null -ne $r1 -and [bool]$r1.ok) "json=$($run1.Text)"
$promoted = [string]$r1.promoted
Assert-True "retention-promoted" ($promoted -match '^Lishoufu-backup-week-\d{4}-W\d{2}\.lsfbak$') "promoted=$promoted"
$promotedPath = if ($promoted -ne "") { Join-Path $Weekly $promoted } else { "" }
Assert-True "retention-promoted-copy" ($promotedPath -ne "" -and (Test-Path -LiteralPath $promotedPath) -and
    ((Get-FileHash -Algorithm SHA256 $promotedPath).Hash.ToLowerInvariant() -eq $newestHash)) "promoted copy/hash mismatch"
Assert-True "retention-daily-count" (@(Get-ChildItem -LiteralPath $Daily -File -Filter "Lishoufu-backup-2026*.lsfbak").Count -eq 7) "daily=$(@(Get-ChildItem -LiteralPath $Daily -File -Filter 'Lishoufu-backup-2026*.lsfbak').Count)"
Assert-True "retention-weekly-count" (@(Get-ChildItem -LiteralPath $Weekly -File -Filter "Lishoufu-backup-week-*.lsfbak").Count -eq 4) "weekly=$(@(Get-ChildItem -LiteralPath $Weekly -File -Filter 'Lishoufu-backup-week-*.lsfbak').Count)"
Assert-True "retention-oldest-pruned" (-not (Test-Path -LiteralPath (Join-Path $Daily "Lishoufu-backup-20261001-033000.lsfbak")) -and
    (Test-Path -LiteralPath $newestDaily)) "oldest not pruned or newest missing"
Assert-True "retention-removed-lists" (@($r1.removedDaily).Count -eq 4 -and @($r1.removedWeekly).Count -eq 3) "removedDaily=$(@($r1.removedDaily) -join ',') removedWeekly=$(@($r1.removedWeekly) -join ',')"
Assert-True "retention-untouched" ((Test-Path -LiteralPath (Join-Path $Daily "Lishoufu-backup-evil.lsfbak")) -and
    (Test-Path -LiteralPath (Join-Path $Daily "Other.lsfbak")) -and
    (Test-Path -LiteralPath (Join-Path $Daily "Lishoufu-backup-20260101-000000.lsfbak.bak")) -and
    (Test-Path -LiteralPath (Join-Path $Root "backups/backup.key")) -and
    (Test-Path -LiteralPath (Join-Path $Manual "keep.txt"))) "retention touched a non-matching file"
Assert-True "retention-manual-untouched" (@(Get-ChildItem -LiteralPath $Manual -File -Filter "*.lsfbak").Count -eq 0) "manual pruned"

$run2 = Invoke-Php @("--data-root=`"$Root`"", "--daily-keep=7", "--weekly-keep=4", "--json")
$r2 = $null; try { $r2 = $run2.Stdout | ConvertFrom-Json } catch { }
Assert-True "retention-idempotent" ($run2.ExitCode -eq 0 -and [string]$r2.promoted -eq "" -and
    @($r2.removedDaily).Count -eq 0 -and @($r2.removedWeekly).Count -eq 0) "run2=$($run2.Text)"

# A stale daily container from a previous week must not be relabelled as this
# week's archive by a retention-only run.
$StaleRoot = Join-Path $OutDir "staleret"
New-Item -ItemType Directory -Force -Path (Join-Path $StaleRoot "backups/daily"), (Join-Path $StaleRoot "backups/weekly") | Out-Null
Write-Utf8 (Join-Path $StaleRoot "backups/daily/Lishoufu-backup-20260101-033000.lsfbak") "stale`n"
$staleRun = Invoke-Php @("--data-root=`"$StaleRoot`"", "--json")
$staleJson = $null; try { $staleJson = $staleRun.Stdout | ConvertFrom-Json } catch { }
Assert-True "retention-stale-no-promotion" ($staleRun.ExitCode -eq 0 -and [string]$staleJson.promoted -eq "") "stale=$($staleRun.Text)"
Assert-True "retention-stale-keeps-daily" ((Test-Path -LiteralPath (Join-Path $StaleRoot "backups/daily/Lishoufu-backup-20260101-033000.lsfbak")) -and
    @(Get-ChildItem -LiteralPath (Join-Path $StaleRoot "backups/weekly") -File).Count -eq 0) "stale daily moved or weekly created"
Remove-TestTree $StaleRoot

# 2. backup-scheduled.ps1 -RetentionOnly writes a report.
$retentionOnly = Invoke-PsScript $ScheduledScript @(
    "-InstallRoot=`"$Stage`"", "-DataRoot=`"$Root`"", "-RetentionOnly", "-Json"
)
Write-Utf8 (Join-Path $OutDir "retention-only.out.txt") $retentionOnly.Text
Assert-True "schedule-retention-only-exit" ($retentionOnly.ExitCode -eq 0) "exit=$($retentionOnly.ExitCode) out=$($retentionOnly.Text)"
$latestReportPath = Join-Path $Diagnostics "backup-report.json"
Assert-True "schedule-retention-report" (Test-Path -LiteralPath $latestReportPath) "report missing"
if (Test-Path -LiteralPath $latestReportPath) {
    $latest = Read-Json $latestReportPath
    Assert-True "schedule-retention-report-ok" ([bool]$latest.ok -and [bool]$latest.retentionOk -and [string]$latest.trigger -eq "scheduled") "report=$($latest | ConvertTo-Json -Compress)"
}

# 3. Fake install root: scheduled/manual orchestration without DB or secrets.
$FakeRoot = Join-Path $OutDir "fakeroot"
$FakeScripts = Join-Path $FakeRoot "server/scripts"
New-Item -ItemType Directory -Force -Path $FakeScripts | Out-Null
$fakeWrapper = @'
param(
    [string]$InstallRoot, [string]$DataRoot, [string]$Out,
    [string]$RecoveryPassphraseFile, [string]$VendorRecipientFile,
    [string]$VendorPublicKeysFile, [switch]$Verify, [string]$Container,
    [string]$ExtractTo, [switch]$Json
)
$ErrorActionPreference = "Stop"
if ($env:FAKE_BACKUP_FAIL -eq "1") {
    [Console]::Error.WriteLine("BACKUP_FAIL password=SuperSecretValue")
    exit 2
}
$dir = Split-Path -Parent $Out
if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
[IO.File]::WriteAllText($Out, "FAKE-CONTAINER", (New-Object System.Text.UTF8Encoding($false)))
$sha = (Get-FileHash -Algorithm SHA256 $Out).Hash.ToLowerInvariant()
$mode = if ($VendorRecipientFile -ne "") { "portable" } else { "local-only" }
$result = [ordered]@{
    ok = $true; container = $Out; containerSize = 14; containerSha256 = $sha; mode = $mode
    recipients = @([ordered]@{ type = "argon2id"; keyId = "fake-recovery" })
    files = 1; installationId = "FAKE"; shopCode = "SH-FAKE"
}
Write-Output ($result | ConvertTo-Json -Depth 6 -Compress)
exit 0
'@
Write-Utf8 (Join-Path $FakeScripts "backup-instance.ps1") ($fakeWrapper + "`n")

$vendorDoc = Join-Path $FakeRoot "recovery-recipient.json"
Write-Utf8 $vendorDoc ('{"payload":{"documentType":"recovery-recipient"}}' + "`n")
$scheduled = Invoke-PsScript $ScheduledScript @(
    "-InstallRoot=`"$FakeRoot`"", "-DataRoot=`"$Root`"", "-Trigger", "scheduled",
    "-VendorRecipientFile=`"$vendorDoc`"", "-NoRetention", "-Json"
)
Write-Utf8 (Join-Path $OutDir "scheduled-fake.out.txt") $scheduled.Text
Assert-True "schedule-fake-exit" ($scheduled.ExitCode -eq 0) "exit=$($scheduled.ExitCode) out=$($scheduled.Text)"
$scheduledJson = $null; try { $scheduledJson = $scheduled.Stdout | ConvertFrom-Json } catch { }
Assert-True "schedule-fake-ok" ($null -ne $scheduledJson -and [bool]$scheduledJson.ok -and [bool]$scheduledJson.backupOk -and
    [string]$scheduledJson.trigger -eq "scheduled" -and [string]$scheduledJson.mode -eq "portable") "json=$($scheduled.Text)"
$dailyContainer = [string]$scheduledJson.container
Assert-True "schedule-fake-daily-path" ($dailyContainer -like "*\backups\daily\Lishoufu-backup-*.lsfbak" -and
    (Test-Path -LiteralPath $dailyContainer)) "container=$dailyContainer"
Assert-True "schedule-fake-report-files" ((Test-Path -LiteralPath $latestReportPath) -and
    (@(Get-ChildItem -LiteralPath $Reports -File -Filter "scheduled-*.json").Count -ge 1) -and
    (Test-Path -LiteralPath (Join-Path $Root "backups/backup-history.jsonl"))) "reports/history missing"
$reportText = Get-Content -LiteralPath $latestReportPath -Raw
Assert-True "schedule-fake-report-no-secret" ($reportText -notmatch "SuperSecretValue") "report leaked secret"

$manualRun = Invoke-PsScript $ScheduledScript @(
    "-InstallRoot=`"$FakeRoot`"", "-DataRoot=`"$Root`"", "-Trigger", "manual", "-Json"
)
$manualJson = $null; try { $manualJson = $manualRun.Stdout | ConvertFrom-Json } catch { }
Assert-True "schedule-manual-exit" ($manualRun.ExitCode -eq 0 -and [string]$manualJson.trigger -eq "manual" -and
    [string]$manualJson.mode -eq "local-only" -and ([string]$manualJson.container -like "*\backups\manual\Lishoufu-manual-*.lsfbak")) "exit=$($manualRun.ExitCode) json=$($manualRun.Text)"
Assert-True "schedule-manual-no-prune" (@(Get-ChildItem -LiteralPath $Weekly -File).Count -eq 4) "manual run pruned weekly"

$failRun = Invoke-PsScript $ScheduledScript @(
    "-InstallRoot=`"$FakeRoot`"", "-DataRoot=`"$Root`"", "-Trigger", "manual", "-Json"
) @{ FAKE_BACKUP_FAIL = "1" }
Assert-True "schedule-failure-exit" ($failRun.ExitCode -eq 2) "exit=$($failRun.ExitCode) out=$($failRun.Text)"
$failLatest = Read-Json $latestReportPath
Assert-True "schedule-failure-report" ((-not [bool]$failLatest.ok) -and ([string]$failLatest.error -match "\[REDACTED\]") -and
    ([string]$failLatest.error -notmatch "SuperSecretValue")) "report=$($failLatest | ConvertTo-Json -Compress)"

# 4. backup-now.ps1 forwards to backup-scheduled.ps1 with the manual trigger.
$NowRoot = Join-Path $OutDir "nowroot"
$NowScripts = Join-Path $NowRoot "server/scripts"
New-Item -ItemType Directory -Force -Path $NowScripts | Out-Null
$fakeScheduled = @'
param([string]$InstallRoot, [string]$DataRoot, [string]$Trigger, [switch]$Json)
$data = [ordered]@{ trigger = $Trigger; installRoot = $InstallRoot; dataRoot = $DataRoot; json = [bool]$Json }
[IO.File]::WriteAllText((Join-Path $DataRoot "forwarded.json"), ($data | ConvertTo-Json -Compress),
    (New-Object System.Text.UTF8Encoding($false)))
Write-Output ($data | ConvertTo-Json -Compress)
exit 0
'@
Write-Utf8 (Join-Path $NowScripts "backup-scheduled.ps1") ($fakeScheduled + "`n")
$forwardRoot = Join-Path $OutDir "forwarddata"
New-Item -ItemType Directory -Force -Path $forwardRoot | Out-Null
$forward = Invoke-PsScript $NowScript @("-InstallRoot=`"$NowRoot`"", "-DataRoot=`"$forwardRoot`"", "-Json")
Assert-True "backup-now-forward" ($forward.ExitCode -eq 0 -and (Test-Path -LiteralPath (Join-Path $forwardRoot "forwarded.json"))) "exit=$($forward.ExitCode) out=$($forward.Text)"
if (Test-Path -LiteralPath (Join-Path $forwardRoot "forwarded.json")) {
    $forwarded = Read-Json (Join-Path $forwardRoot "forwarded.json")
    Assert-True "backup-now-manual-trigger" ([string]$forwarded.trigger -eq "manual" -and [bool]$forwarded.json) "forwarded=$($forwarded | ConvertTo-Json -Compress)"
}

# 5. Task definition (dry run), and real registration when elevated.
$definitionRun = Invoke-PsScript $ScheduleScript @(
    "-Action", "Status", "-DryRun", "-InstallRoot=`"$Stage`"", "-DataRoot=`"$Root`"", "-Json"
)
$definition = $null; try { $definition = $definitionRun.Stdout | ConvertFrom-Json } catch { }
Assert-True "schedule-definition" ($definitionRun.ExitCode -eq 0 -and [string]$definition.definition.trigger -eq "daily 03:30" -and
    [string]$definition.definition.principal -eq "SYSTEM" -and [string]$definition.definition.execute -eq "powershell.exe" -and
    [string]$definition.definition.arguments -match "backup-scheduled\.ps1") "definition=$($definitionRun.Text)"

if (Test-IsElevated) {
    $taskName = "LishoufuDailyBackupTest-" + ([guid]::NewGuid().ToString("N").Substring(0, 8))
    $taskPath = "\"
    try {
        $register = Invoke-PsScript $ScheduleScript @(
            "-Action", "Register", "-InstallRoot=`"$Stage`"", "-DataRoot=`"$Root`"",
            "-TaskName=`"$taskName`"", "-TaskPath=`"$taskPath`"", "-Json"
        )
        Assert-True "schedule-register" ($register.ExitCode -eq 0) "exit=$($register.ExitCode) out=$($register.Text)"
        $status = Invoke-PsScript $ScheduleScript @(
            "-Action", "Status", "-InstallRoot=`"$Stage`"", "-DataRoot=`"$Root`"",
            "-TaskName=`"$taskName`"", "-TaskPath=`"$taskPath`"", "-Json"
        )
        $statusJson = $null; try { $statusJson = $status.Stdout | ConvertFrom-Json } catch { }
        Assert-True "schedule-register-status" ($status.ExitCode -eq 0 -and [string]$statusJson.status.state -match "Ready|Running") "status=$($status.Text)"
    } finally {
        Invoke-PsScript $ScheduleScript @(
            "-Action", "Unregister", "-InstallRoot=`"$Stage`"", "-DataRoot=`"$Root`"",
            "-TaskName=`"$taskName`"", "-TaskPath=`"$taskPath`"", "-Json"
        ) | Out-Null
    }
} else {
    $results.Add([pscustomobject]@{ name = "schedule-register-skipped-not-elevated"; pass = $true; detail = "run elevated on the clean VM" })
}

Remove-TestTree $Root
Remove-TestTree $FakeRoot
Remove-TestTree $NowRoot
Remove-TestTree $forwardRoot

$reportSummary = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    elevated = (Test-IsElevated)
    checks = $results.Count
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "schedule-results.json") ((ConvertTo-Json -InputObject $reportSummary -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("OFF-06_SCHEDULE_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-06_SCHEDULE_PASS $OutDir ($($results.Count) checks)"
exit 0
