<#
.SYNOPSIS
Run one OFF-06 encrypted backup for the 03:30 scheduled task or the manual
"backup now" entry, then apply the 7-day + 4-week retention policy.

Automatic backups are written to backups\daily. Manual backups are written to
backups\manual and are never pruned automatically. When a signed vendor
recovery-recipient document exists at config\recovery-recipient.json it is used
as the disaster-recovery recipient (the container is portable); otherwise the
container is local-only and must stay on this machine.
#>
param(
    [string]$InstallRoot = "C:\Lishoufu",
    [string]$DataRoot = "C:\ProgramData\Lishoufu",
    [ValidateSet("scheduled", "manual")][string]$Trigger = "scheduled",
    [string]$RecoveryPassphraseFile = "",
    [string]$VendorRecipientFile = "",
    [string]$VendorPublicKeysFile = "",
    [int]$DailyKeep = 7,
    [int]$WeeklyKeep = 4,
    [switch]$RetentionOnly,
    [switch]$NoRetention,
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

function Protect-ReportText([string]$Text) {
    if ($null -eq $Text) { return "" }
    $value = [string]$Text
    # Never copy credentials into the backup report/audit trail.
    $value = [regex]::Replace($value, '(?i)(password|passwd|pwd|db_pass|passphrase|secret|token)\s*[:=]\s*[^\s,;"'']+', '$1=[REDACTED]')
    $value = [regex]::Replace($value, '(?i)Bearer\s+[A-Za-z0-9._~+\/=-]{8,}', 'Bearer [REDACTED]')
    return $value
}

function Invoke-DotNetProcess([string]$Exe, [string[]]$Arguments) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $Exe
    $psi.Arguments = ($Arguments -join " ")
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
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out.Trim(); Stderr = $err.Trim(); Text = (($out + $err).Trim()) }
}

function Invoke-Php([string]$PhpExe, [string]$PhpIni, [string]$Script, [string[]]$Arguments) {
    $line = @("-c", "`"$PhpIni`"", "`"$Script`"") + $Arguments
    return Invoke-DotNetProcess $PhpExe $line
}

function Get-DefaultVendorRecipient([string]$Root) {
    if ($VendorRecipientFile -ne "") { return $VendorRecipientFile }
    $candidate = Join-Path $Root "config\recovery-recipient.json"
    if (Test-Path -LiteralPath $candidate) { return $candidate }
    return ""
}

function Invoke-Retention([string]$PhpExe, [string]$PhpIni, [string]$Script, [string]$Root) {
    $r = Invoke-Php $PhpExe $PhpIni $Script @(
        "--data-root=`"$Root`"", "--daily-keep=$DailyKeep", "--weekly-keep=$WeeklyKeep", "--json"
    )
    if ($r.ExitCode -ne 0) {
        return [pscustomobject]@{ ok = $false; error = (Protect-ReportText $r.Text); raw = $null }
    }
    $parsed = $null
    try { $parsed = $r.Stdout | ConvertFrom-Json } catch { }
    if ($null -eq $parsed) {
        return [pscustomobject]@{ ok = $false; error = "retention output is not JSON"; raw = $null }
    }
    return [pscustomobject]@{ ok = $true; error = ""; raw = $parsed }
}

$backupsDir = Join-Path $DataRoot "backups"
$diagnosticsDir = Join-Path $DataRoot "diagnostics"
$reportsDir = Join-Path $backupsDir "reports"
New-Item -ItemType Directory -Force -Path $backupsDir, $diagnosticsDir, $reportsDir | Out-Null

$phpExe = Join-Path $InstallRoot "server\php\php.exe"
$phpIni = Join-Path $InstallRoot "server\php\php.ini"
$backupWrapper = Join-Path $InstallRoot "server\scripts\backup-instance.ps1"
$retentionScript = Join-Path $InstallRoot "server\scripts\backup-retention.php"
if (-not (Test-Path -LiteralPath $backupWrapper)) { $backupWrapper = Join-Path $PSScriptRoot "backup-instance.ps1" }
if (-not (Test-Path -LiteralPath $retentionScript)) { $retentionScript = Join-Path $PSScriptRoot "backup-retention.php" }
if (-not (Test-Path -LiteralPath $phpExe)) { $phpExe = Join-Path (Split-Path -Parent (Split-Path -Parent $PSScriptRoot)) "offline/staging/server/php/php.exe" }
if (-not (Test-Path -LiteralPath $phpIni)) { $phpIni = Join-Path (Split-Path -Parent $phpExe) "php.ini" }

$at = (Get-Date).ToString("o")
$stamp = (Get-Date).ToString("yyyyMMdd-HHmmss")
$runId = $stamp + "-" + ([guid]::NewGuid().ToString("N").Substring(0, 6))
$report = [ordered]@{
    schemaVersion = 1
    at = $at
    trigger = $Trigger
    ok = $false
    backupOk = $false
    retentionOk = $false
    container = $null
    containerSha256 = $null
    mode = $null
    recipients = @()
    files = 0
    containerSize = 0
    retention = $null
    error = $null
}

try {
    if (Test-Path -LiteralPath (Join-Path $backupsDir "maintenance.flag")) {
        throw "maintenance.flag exists; restore is in progress"
    }
    if ($RetentionOnly) {
        if (-not (Test-Path -LiteralPath $retentionScript)) { throw "backup-retention.php is missing" }
        if (-not (Test-Path -LiteralPath $phpExe)) { throw "php.exe is missing" }
        $retention = Invoke-Retention $phpExe $phpIni $retentionScript $DataRoot
        $report.retention = $retention.raw
        $report.retentionOk = [bool]$retention.ok
        $report.ok = [bool]$retention.ok
        if (-not $retention.ok) { $report.error = $retention.error }
    } else {
        if (-not (Test-Path -LiteralPath $backupWrapper)) { throw "backup-instance.ps1 is missing" }
        $outDir = Join-Path $backupsDir $(if ($Trigger -eq "manual") { "manual" } else { "daily" })
        New-Item -ItemType Directory -Force -Path $outDir | Out-Null
        $prefix = if ($Trigger -eq "manual") { "Lishoufu-manual" } else { "Lishoufu-backup" }
        # Container names are the retention contract:
        #   daily  Lishoufu-backup-YYYYMMDD-HHMMSS.lsfbak
        #   weekly Lishoufu-backup-week-YYYY-Www.lsfbak
        # The report id may carry a random suffix; the container must not.
        $container = Join-Path $outDir "$prefix-$stamp.lsfbak"
        if (Test-Path -LiteralPath $container) {
            throw "backup container already exists for this second; retry: $container"
        }
        $vendorDoc = Get-DefaultVendorRecipient $DataRoot
        $argsList = @(
            "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass",
            "-File", "`"$backupWrapper`"",
            "-InstallRoot", "`"$InstallRoot`"", "-DataRoot", "`"$DataRoot`"",
            "-Out", "`"$container`"", "-Json"
        )
        if ($RecoveryPassphraseFile -ne "") { $argsList += @("-RecoveryPassphraseFile", "`"$RecoveryPassphraseFile`"") }
        if ($vendorDoc -ne "") { $argsList += @("-VendorRecipientFile", "`"$vendorDoc`"") }
        if ($VendorPublicKeysFile -ne "") { $argsList += @("-VendorPublicKeysFile", "`"$VendorPublicKeysFile`"") }
        $run = Invoke-DotNetProcess "powershell.exe" $argsList
        if ($run.ExitCode -ne 0) { throw (Protect-ReportText $run.Text) }
        $result = $null
        try { $result = $run.Stdout | ConvertFrom-Json } catch { }
        if ($null -eq $result -or -not [bool]$result.ok -or -not (Test-Path -LiteralPath $container)) {
            throw "backup did not produce a valid container"
        }
        $report.backupOk = $true
        $report.container = $container
        $report.containerSha256 = [string]$result.containerSha256
        $report.mode = [string]$result.mode
        $report.recipients = @($result.recipients)
        $report.files = [int]$result.files
        $report.containerSize = [int]$result.containerSize

        if (-not $NoRetention -and $Trigger -eq "scheduled") {
            if (-not (Test-Path -LiteralPath $retentionScript)) { throw "backup-retention.php is missing" }
            $retention = Invoke-Retention $phpExe $phpIni $retentionScript $DataRoot
            $report.retention = $retention.raw
            $report.retentionOk = [bool]$retention.ok
            if (-not $retention.ok) { $report.error = $retention.error }
        } else {
            $report.retentionOk = $true
        }
        $report.ok = ($report.backupOk -and $report.retentionOk)
    }
} catch {
    $report.ok = $false
    $report.error = Protect-ReportText $_.Exception.Message
}

$reportPath = Join-Path $reportsDir ("$Trigger-$runId.json")
Write-Utf8 $reportPath (($report | ConvertTo-Json -Depth 8) + "`n")
Write-Utf8 (Join-Path $diagnosticsDir "backup-report.json") (($report | ConvertTo-Json -Depth 8) + "`n")
$history = [ordered]@{
    at = $report.at; trigger = $report.trigger; ok = $report.ok
    container = $report.container; containerSha256 = $report.containerSha256
    mode = $report.mode; containerSize = $report.containerSize
    retention = $report.retention; error = $report.error
}
try {
    Add-Content -LiteralPath (Join-Path $backupsDir "backup-history.jsonl") `
        -Value (($history | ConvertTo-Json -Compress -Depth 8)) -Encoding UTF8
} catch {
    # A missing audit line must not hide the backup result.
}

if ($Json) {
    Write-Output (($report | ConvertTo-Json -Depth 8))
} elseif ($report.ok) {
    Write-Output "BACKUP_SCHEDULED_OK $reportPath"
} else {
    [Console]::Error.WriteLine("BACKUP_SCHEDULED_FAIL " + [string]$report.error)
}
if ($report.ok) { exit 0 }
exit 2
