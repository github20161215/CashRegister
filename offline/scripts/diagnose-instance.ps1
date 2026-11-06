<#
.SYNOPSIS
Build the OFF-06 diagnostics bundle.

The bundle contains service/port/disk/extension/license/backup summaries and
redacted log tails. It never contains offline.env, mysql-root.txt,
admin-initial-password.txt, clock.key, backup.key, tokens or passphrases.
#>
param(
    [Parameter(Mandatory = $true)][string]$InstallRoot,
    [string]$DataRoot = "C:\ProgramData\Lishoufu",
    [string]$Out = "",
    [switch]$NoLogs,
    [switch]$Json
)

$ErrorActionPreference = "Stop"

$InstallRoot = [IO.Path]::GetFullPath($InstallRoot).TrimEnd('\', '/')
$PhpExe = Join-Path $InstallRoot "server\php\php.exe"
$PhpIni = Join-Path $InstallRoot "server\php\php.ini"
$Tool = Join-Path $InstallRoot "server\scripts\diagnose-instance.php"
if (-not (Test-Path -LiteralPath $Tool)) { $Tool = Join-Path $PSScriptRoot "diagnose-instance.php" }
foreach ($required in @($PhpExe, $PhpIni, $Tool)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}

$argsList = @("-c", "`"$PhpIni`"", "`"$Tool`"", "--install-root=`"$InstallRoot`"", "--data-root=`"$DataRoot`"")
if ($Out -ne "") { $argsList += "--out=`"$Out`"" }
if ($NoLogs) { $argsList += "--no-logs" }
if ($Json) { $argsList += "--json" }

$psi = New-Object System.Diagnostics.ProcessStartInfo
$psi.FileName = $PhpExe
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
    [Console]::Error.WriteLine(("DIAG_FAIL " + (($err + $out).Trim())).Trim())
    exit $code
}
Write-Output $out.Trim()
exit 0
