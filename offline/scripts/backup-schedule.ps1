<#
.SYNOPSIS
Register, inspect or remove the OFF-06 daily 03:30 backup task.

The task runs as SYSTEM (no stored account password) and starts
backup-scheduled.ps1 with the install/data roots. Scheduled containers are
written to backups\daily and retained 7 days + 4 weeks. A signed vendor
recovery-recipient document at config\recovery-recipient.json makes the daily
containers portable; without it they are local-only and must not leave the
machine.

Use -DryRun to print the task definition without registering it. Registration
requires an elevated shell (the installer runs elevated).
#>
param(
    [ValidateSet("Register", "Unregister", "Status")][string]$Action = "Status",
    [string]$InstallRoot = "C:\Lishoufu",
    [string]$DataRoot = "C:\ProgramData\Lishoufu",
    [string]$TaskName = "LishoufuDailyBackup",
    [string]$TaskPath = "\",
    [string]$RecoveryPassphraseFile = "",
    [string]$VendorRecipientFile = "",
    [string]$VendorPublicKeysFile = "",
    [switch]$DryRun,
    [switch]$Json
)

$ErrorActionPreference = "Stop"

function Write-Utf8([string]$Path, [string]$Text) {
    $parent = Split-Path -Parent $Path
    if ($parent -and -not (Test-Path -LiteralPath $parent)) {
        New-Item -ItemType Directory -Force -Path $parent | Out-Null
    }
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}

$script = Join-Path $InstallRoot "server\scripts\backup-scheduled.ps1"
if (-not (Test-Path -LiteralPath $script)) {
    $script = Join-Path $PSScriptRoot "backup-scheduled.ps1"
}
if (-not (Test-Path -LiteralPath $script)) { throw "backup-scheduled.ps1 is missing" }

$argumentParts = @(
    "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass",
    "-File", "`"$script`"",
    "-InstallRoot", "`"$InstallRoot`"", "-DataRoot", "`"$DataRoot`"", "-Trigger", "scheduled"
)
if ($RecoveryPassphraseFile -ne "") { $argumentParts += @("-RecoveryPassphraseFile", "`"$RecoveryPassphraseFile`"") }
if ($VendorRecipientFile -ne "") { $argumentParts += @("-VendorRecipientFile", "`"$VendorRecipientFile`"") }
if ($VendorPublicKeysFile -ne "") { $argumentParts += @("-VendorPublicKeysFile", "`"$VendorPublicKeysFile`"") }
$argumentLine = $argumentParts -join " "

$definition = [ordered]@{
    schemaVersion = 1
    taskName = $TaskName
    taskPath = $TaskPath
    execute = "powershell.exe"
    arguments = $argumentLine
    workingDirectory = $InstallRoot
    trigger = "daily 03:30"
    principal = "SYSTEM"
    runLevel = "Highest"
    multipleInstances = "IgnoreNew"
    startWhenAvailable = $true
    executionTimeLimit = "PT1H"
}

if ($Action -eq "Status" -or $DryRun) {
    $status = $null
    if ($Action -eq "Status") {
        try {
            $task = Get-ScheduledTask -TaskName $TaskName -TaskPath $TaskPath -ErrorAction Stop
            $info = Get-ScheduledTaskInfo -TaskName $TaskName -TaskPath $TaskPath
            $status = [ordered]@{
                state = [string]$task.State
                lastRunTime = $info.LastRunTime
                lastTaskResult = $info.LastTaskResult
                nextRunTime = $info.NextRunTime
                numberOfMissedRuns = $info.NumberOfMissedRuns
            }
        } catch {
            $status = [ordered]@{ state = "Missing"; error = $_.Exception.Message }
        }
    }
    $payload = [ordered]@{ ok = $true; action = "Status"; definition = $definition; status = $status }
    if ($Json) { Write-Output ($payload | ConvertTo-Json -Depth 8) }
    else { Write-Output ("BACKUP_SCHEDULE_STATUS " + (($status) | ConvertTo-Json -Compress)) }
    exit 0
}

if ($Action -eq "Unregister") {
    $removed = $false
    try {
        $existing = Get-ScheduledTask -TaskName $TaskName -TaskPath $TaskPath -ErrorAction Stop
        if ($existing) {
            Unregister-ScheduledTask -TaskName $TaskName -TaskPath $TaskPath -Confirm:$false
            $removed = $true
        }
    } catch { }
    $payload = [ordered]@{ ok = $true; action = "Unregister"; removed = $removed; taskName = $TaskName }
    if ($Json) { Write-Output ($payload | ConvertTo-Json -Depth 5) }
    else { Write-Output ("BACKUP_SCHEDULE_UNREGISTERED removed=$removed") }
    exit 0
}

try {
    $taskAction = New-ScheduledTaskAction -Execute "powershell.exe" -Argument $argumentLine -WorkingDirectory $InstallRoot
    $trigger = New-ScheduledTaskTrigger -Daily -At "03:30"
    $principal = New-ScheduledTaskPrincipal -UserId "SYSTEM" -LogonType ServiceAccount -RunLevel Highest
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable `
        -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 1) `
        -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
    Register-ScheduledTask -TaskName $TaskName -TaskPath $TaskPath -Action $taskAction -Trigger $trigger `
        -Principal $principal -Settings $settings -Force | Out-Null
    $payload = [ordered]@{
        ok = $true; action = "Register"; taskName = $TaskName; taskPath = $TaskPath
        definition = $definition
    }
    if ($Json) { Write-Output ($payload | ConvertTo-Json -Depth 8) }
    else { Write-Output "BACKUP_SCHEDULE_REGISTERED $TaskName" }
    exit 0
} catch {
    $payload = [ordered]@{
        ok = $false; action = "Register"; taskName = $TaskName
        error = $_.Exception.Message
    }
    if ($Json) { Write-Output ($payload | ConvertTo-Json -Depth 5) }
    else { [Console]::Error.WriteLine("BACKUP_SCHEDULE_FAIL " + $_.Exception.Message) }
    exit 2
}
