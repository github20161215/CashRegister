<#
.SYNOPSIS
Render the offline nginx configuration and select the initial listen address.

.PARAMETER Mode
local (default) binds 127.0.0.1 only. lan binds 0.0.0.0 and requires -AllowLan;
OFF-09 is the acceptance gate for actually exposing 8081 to the shop LAN.

This script only writes configuration and runs `nginx -t`; it does not start or
reload nginx (install-services.ps1 runs it before service registration).
#>
param(
    [Parameter(Mandatory = $true)][string]$InstallRoot,
    [Parameter(Mandatory = $true)][string]$DataRoot,
    [int]$Port = 8081,
    [int]$FastcgiPort = 9000,
    [ValidateSet("local", "lan")][string]$Mode = "local",
    [switch]$AllowLan,
    [string]$NginxExe = "",
    [string]$Template = "",
    [switch]$SkipTest
)

$ErrorActionPreference = "Stop"

function Write-Utf8([string]$Path, [string]$Text) {
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}

# nginx writes successful `-t` output to stderr. Capture both streams through
# System.Diagnostics.Process: Start-Process -Wait can race with a fast-exiting
# child and throw "process has exited" before ExitCode is available.
function Invoke-NginxCommand([string]$Exe, [string]$Root, [string[]]$Extra) {
    $argsLine = "-p `"$Root`" -c `"conf/nginx.conf`" " + ($Extra -join " ")
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $Exe
    $psi.Arguments = $argsLine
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

try {
    if ($Port -lt 1 -or $Port -gt 65535) { throw "invalid HTTP port: $Port" }
    if ($FastcgiPort -lt 1 -or $FastcgiPort -gt 65535) { throw "invalid FastCGI port: $FastcgiPort" }
    if ($Mode -eq "lan" -and -not $AllowLan) {
        throw "LAN listen requires -AllowLan (OFF-09 gate); refusing to expose 0.0.0.0:$Port"
    }

    $InstallRoot = [IO.Path]::GetFullPath($InstallRoot).TrimEnd('\', '/')
    $DataRoot = [IO.Path]::GetFullPath($DataRoot).TrimEnd('\', '/')
    $NginxRoot = Join-Path $InstallRoot "server\nginx"
    $ConfDir = Join-Path $NginxRoot "conf"
    if ($NginxExe -eq "") { $NginxExe = Join-Path $NginxRoot "nginx.exe" }
    if ($Template -eq "") { $Template = Join-Path $ConfDir "nginx.conf.template" }
    foreach ($required in @($NginxExe, $Template)) {
        if (-not (Test-Path -LiteralPath $required)) { throw "missing nginx configuration input: $required" }
    }

    $dirs = @(
        (Join-Path $DataRoot "data\logs\nginx"),
        (Join-Path $DataRoot "data\runtime\nginx\client_body_temp"),
        (Join-Path $DataRoot "data\runtime\nginx\proxy_temp"),
        (Join-Path $DataRoot "data\runtime\nginx\fastcgi_temp"),
        (Join-Path $DataRoot "data\runtime\nginx\uwsgi_temp"),
        (Join-Path $DataRoot "data\runtime\nginx\scgi_temp"),
        (Join-Path $DataRoot "data\uploads")
    )
    foreach ($dir in $dirs) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }

    $installFwd = ($InstallRoot -replace '\\', '/').TrimEnd('/')
    $dataFwd = ($DataRoot -replace '\\', '/').TrimEnd('/')
    $rendered = [IO.File]::ReadAllText($Template, [Text.Encoding]::UTF8)
    $rendered = $rendered.Replace('__INSTALL_ROOT__', $installFwd).Replace('__DATA_ROOT__', $dataFwd).Replace('__FASTCGI_PORT__', [string]$FastcgiPort)
    if ($rendered -match '__[A-Z_]+__') { throw "nginx template has unreplaced placeholders" }

    $confPath = Join-Path $ConfDir "nginx.conf"
    $listenLocal = Join-Path $ConfDir "listen-local.conf"
    $listenLan = Join-Path $ConfDir "listen-lan.conf"
    $listenActive = Join-Path $ConfDir "listen.active.conf"
    Write-Utf8 $confPath ($rendered.TrimEnd() + "`n")
    Write-Utf8 $listenLocal ("listen 127.0.0.1:$Port;`n")
    Write-Utf8 $listenLan ("listen 0.0.0.0:$Port;`n")
    Write-Utf8 $listenActive ($(if ($Mode -eq "lan") { "listen 0.0.0.0:$Port;`n" } else { "listen 127.0.0.1:$Port;`n" }))

    $testOutput = ""
    $testExit = 0
    if (-not $SkipTest) {
        $nginxPrefix = ($NginxRoot -replace '\\', '/').TrimEnd('/') + '/'
        $test = Invoke-NginxCommand $NginxExe $nginxPrefix @("-t")
        $testOutput = $test.Output
        $testExit = [int]$test.ExitCode
        if ($testExit -ne 0) {
            throw "nginx -t failed (exit $testExit): $testOutput"
        }
    }

    $result = [ordered]@{
        ok = $true
        mode = $Mode
        port = $Port
        fastcgiPort = $FastcgiPort
        installRoot = $InstallRoot
        dataRoot = $DataRoot
        config = $confPath
        activeListen = (Get-Content -LiteralPath $listenActive -Raw).Trim()
        nginxTest = $testOutput
        nginxTestExit = $testExit
    }
    Write-Host ("NGINX_CONFIG_OK " + (ConvertTo-Json -InputObject $result -Compress))
    exit 0
} catch {
    [Console]::Error.WriteLine("NGINX_CONFIG_FAIL " + $_.Exception.Message)
    exit 1
}
