<#
.SYNOPSIS
Create an OFF-06 encrypted backup container (or verify one).

Run elevated: offline.env and the DPAPI backup key are restricted. For a
portable/off-site backup always provide -RecoveryPassphraseFile; without it the
container is local-only and must not leave the machine.
#>
param(
    [Parameter(Mandatory = $true)][string]$InstallRoot,
    [string]$DataRoot = "C:\ProgramData\Lishoufu",
    [string]$Out = "",
    [string]$RecoveryPassphraseFile = "",
    [string]$VendorRecipientFile = "",
    [string]$VendorPublicKeysFile = "",
    [string]$VendorRecoveryPrivateKeyFile = "",
    [switch]$Verify,
    [string]$Container = "",
    [string]$ExtractTo = "",
    [switch]$Json
)

$ErrorActionPreference = "Stop"

try {
    $InstallRoot = [IO.Path]::GetFullPath($InstallRoot).TrimEnd('\', '/')
    $PhpExe = Join-Path $InstallRoot "server\php\php.exe"
    $PhpIni = Join-Path $InstallRoot "server\php\php.ini"
    $Tool = Join-Path $InstallRoot "server\scripts\backup-instance.php"
    if (-not (Test-Path -LiteralPath $Tool)) {
        $Tool = Join-Path $PSScriptRoot "backup-instance.php"
    }
    foreach ($required in @($PhpExe, $PhpIni, $Tool)) {
        if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
    }

    $argsList = @("-c", "`"$PhpIni`"", "`"$Tool`"", "--install-root=`"$InstallRoot`"", "--data-root=`"$DataRoot`"")
    if ($Out -ne "") { $argsList += "--out=`"$Out`"" }
    if ($Container -ne "") { $argsList += "--container=`"$Container`"" }
    if ($RecoveryPassphraseFile -ne "") { $argsList += "--recovery-passphrase-file=`"$RecoveryPassphraseFile`"" }
    if ($VendorRecipientFile -ne "") { $argsList += "--vendor-recipient-file=`"$VendorRecipientFile`"" }
    if ($VendorPublicKeysFile -ne "") { $argsList += "--vendor-public-keys-file=`"$VendorPublicKeysFile`"" }
    if ($VendorRecoveryPrivateKeyFile -ne "") { $argsList += "--vendor-recovery-private-key-file=`"$VendorRecoveryPrivateKeyFile`"" }
    if ($ExtractTo -ne "") { $argsList += "--extract-to=`"$ExtractTo`"" }
    if ($Verify) { $argsList += "--verify" }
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
        [Console]::Error.WriteLine(("BACKUP_FAIL " + (($err + $out).Trim())).Trim())
        exit $code
    }
    Write-Output $out.Trim()
    exit 0
} catch {
    [Console]::Error.WriteLine("BACKUP_FAIL " + $_.Exception.Message)
    exit 2
}
