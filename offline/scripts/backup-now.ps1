<#
.SYNOPSIS
Manual "backup now" entry for OFF-06.

Runs one encrypted backup into backups\manual, writes
diagnostics\backup-report.json plus a per-run report under backups\reports, and
prints the report as JSON. This is the local entry used by a desktop shortcut,
the diagnostics page or the LishoufuSvc POST /backup/now route.
#>
param(
    [string]$InstallRoot = "C:\Lishoufu",
    [string]$DataRoot = "C:\ProgramData\Lishoufu",
    [string]$RecoveryPassphraseFile = "",
    [string]$VendorRecipientFile = "",
    [string]$VendorPublicKeysFile = "",
    [switch]$Json
)

$ErrorActionPreference = "Stop"
$runner = Join-Path $InstallRoot "server\scripts\backup-scheduled.ps1"
if (-not (Test-Path -LiteralPath $runner)) { $runner = Join-Path $PSScriptRoot "backup-scheduled.ps1" }
if (-not (Test-Path -LiteralPath $runner)) { throw "backup-scheduled.ps1 is missing" }

$argsList = @(
    "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass",
    "-File", "`"$runner`"",
    "-InstallRoot", "`"$InstallRoot`"", "-DataRoot", "`"$DataRoot`"", "-Trigger", "manual"
)
if ($RecoveryPassphraseFile -ne "") { $argsList += @("-RecoveryPassphraseFile", "`"$RecoveryPassphraseFile`"") }
if ($VendorRecipientFile -ne "") { $argsList += @("-VendorRecipientFile", "`"$VendorRecipientFile`"") }
if ($VendorPublicKeysFile -ne "") { $argsList += @("-VendorPublicKeysFile", "`"$VendorPublicKeysFile`"") }
if ($Json) { $argsList += "-Json" }

$psi = New-Object System.Diagnostics.ProcessStartInfo
$psi.FileName = "powershell.exe"
$psi.Arguments = ($argsList -join " ")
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

if ($code -ne 0) {
    [Console]::Error.WriteLine(("BACKUP_NOW_FAIL " + (($err + $out).Trim())).Trim())
    exit $code
}
Write-Output $out.Trim()
exit 0
