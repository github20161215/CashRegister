<#
.SYNOPSIS
Update h5_order_url / server.json / installation.json after the shop LAN IP
changes, then print the four-end URLs and the table-QR entry point.

Run elevated: offline.env and installation.json are ACL-restricted. The PHP
tool also regenerates table QR URLs on the next boss-table-qr request (the QR
tokens themselves are stable; reprint the labels). -RecoverOnly rolls back an
interrupted update journal without changing the address.
#>
param(
    [Parameter(Mandatory = $true)][string]$InstallRoot,
    [string]$DataRoot = "C:\ProgramData\Lishoufu",
    [string]$LanIp = "",
    [int]$HttpPort = 8081,
    [string]$Shop = "",
    [switch]$RecoverOnly,
    [switch]$Json
)

$ErrorActionPreference = "Stop"

try {
    $InstallRoot = [IO.Path]::GetFullPath($InstallRoot).TrimEnd('\', '/')
    $PhpExe = Join-Path $InstallRoot "server\php\php.exe"
    $PhpIni = Join-Path $InstallRoot "server\php\php.ini"
    $Tool = Join-Path $InstallRoot "server\scripts\update-lan-url.php"
    if (-not (Test-Path -LiteralPath $Tool)) {
        $Tool = Join-Path $PSScriptRoot "update-lan-url.php"
    }
    foreach ($required in @($PhpExe, $PhpIni, $Tool)) {
        if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
    }

    $argsList = @("-c", "`"$PhpIni`"", "`"$Tool`"", "--data-root=`"$DataRoot`"", "--http-port=$HttpPort")
    if ($LanIp -ne "") { $argsList += "--lan-ip=$LanIp" }
    if ($Shop -ne "") { $argsList += "--shop=`"$Shop`"" }
    if ($RecoverOnly) { $argsList += "--recover-only" }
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
        [Console]::Error.WriteLine(("LAN_URL_UPDATE_FAIL " + (($err + $out).Trim())).Trim())
        exit $code
    }
    Write-Output $out.Trim()
    exit 0
} catch {
    [Console]::Error.WriteLine("LAN_URL_UPDATE_FAIL " + $_.Exception.Message)
    exit 2
}
