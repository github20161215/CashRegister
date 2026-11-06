<#
.SYNOPSIS
Switch nginx between 127.0.0.1-only and 0.0.0.0 LAN listening, with rollback.

.PARAMETER Mode
local (default) or lan. lan requires -AllowLan. OFF-09 is the acceptance gate
for actually opening 8081 to the shop LAN; this script is only the mechanism.

The switch is transactional: the new listen.active.conf must pass `nginx -t`,
and if nginx is running it must reload and show the expected local address. On
any failure the previous active file is restored and nginx is reloaded again.
#>
param(
    [Parameter(Mandatory = $true)][string]$InstallRoot,
    [Parameter(Mandatory = $true)][string]$DataRoot,
    [ValidateSet("local", "lan")][string]$Mode = "local",
    [switch]$AllowLan,
    [int]$Port = 0,
    [string]$NginxExe = "",
    [int]$TimeoutSeconds = 10
)

$ErrorActionPreference = "Stop"

function Write-Utf8([string]$Path, [string]$Text) {
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}

function Write-SwitchAudit([string]$Path, [bool]$Ok, [string]$Mode, [int]$PortNumber, [string]$Detail) {
    try {
        $dir = Split-Path -Parent $Path
        if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
        $record = [ordered]@{
            at = (Get-Date).ToString("o")
            actor = [string]$env:USERNAME
            ok = $Ok
            mode = $Mode
            port = $PortNumber
            detail = $Detail
        }
        $line = (ConvertTo-Json -InputObject $record -Compress) + "`n"
        [IO.File]::AppendAllText($Path, $line, (New-Object System.Text.UTF8Encoding($false)))
    } catch {
        # Audit failure must not change the switch result.
    }
}

function Invoke-Nginx([string]$Root, [string]$Exe, [string[]]$Arguments) {
    $prefix = ($Root -replace '\\', '/').TrimEnd('/') + '/'
    $argsLine = "-p `"$prefix`" -c `"conf/nginx.conf`" " + ($Arguments -join " ")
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

function Restart-NginxService([string]$ServiceName, [int]$TimeoutSeconds) {
    $service = Get-Service -Name $ServiceName -ErrorAction Stop
    if ($service.Status -ne "Stopped") {
        Stop-Service -Name $ServiceName -Force
        $service.WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Stopped,
            [TimeSpan]::FromSeconds($TimeoutSeconds))
    }
    Start-Service -Name $ServiceName
    $service.WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Running,
        [TimeSpan]::FromSeconds($TimeoutSeconds))
}

$auditLog = ""
try {
    if ($Mode -eq "lan" -and -not $AllowLan) {
        throw "LAN listen requires -AllowLan (OFF-09 gate); refusing to expose 0.0.0.0"
    }
    $InstallRoot = [IO.Path]::GetFullPath($InstallRoot).TrimEnd('\', '/')
    $DataRoot = [IO.Path]::GetFullPath($DataRoot).TrimEnd('\', '/')
    $auditLog = Join-Path $DataRoot "data\logs\nginx\listen-switch.log"
    $NginxRoot = Join-Path $InstallRoot "server\nginx"
    $ConfDir = Join-Path $NginxRoot "conf"
    if ($NginxExe -eq "") { $NginxExe = Join-Path $NginxRoot "nginx.exe" }
    $listenLocal = Join-Path $ConfDir "listen-local.conf"
    $listenLan = Join-Path $ConfDir "listen-lan.conf"
    $listenActive = Join-Path $ConfDir "listen.active.conf"
    $listenBackup = Join-Path $ConfDir "listen.active.bak"
    foreach ($required in @($NginxExe, $listenLocal, $listenLan)) {
        if (-not (Test-Path -LiteralPath $required)) {
            throw "nginx is not configured yet (missing $required); run configure-nginx.ps1 first"
        }
    }
    if ($Port -le 0) {
        $m = [regex]::Match((Get-Content -LiteralPath $listenLocal -Raw), ':(\d+);')
        if (-not $m.Success) { throw "cannot read port from $listenLocal" }
        $Port = [int]$m.Groups[1].Value
    }

    $desired = if ($Mode -eq "lan") { $listenLan } else { $listenLocal }
    $expectedAddress = if ($Mode -eq "lan") { "0.0.0.0" } else { "127.0.0.1" }
    $hadActive = Test-Path -LiteralPath $listenActive
    if ($hadActive) { Copy-Item -LiteralPath $listenActive -Destination $listenBackup -Force }
    # Replace the included file atomically; a killed switch must never leave a
    # partial listen directive for the next nginx start/reload.
    $tempActive = Join-Path $ConfDir ("listen.active.tmp-" + [guid]::NewGuid().ToString("N"))
    $replaceBackup = Join-Path $ConfDir ("listen.active.replaced-" + [guid]::NewGuid().ToString("N"))
    try {
        Copy-Item -LiteralPath $desired -Destination $tempActive -Force
        if ($hadActive) {
            # File.Replace needs an explicit backup path on .NET Framework.
            [IO.File]::Replace($tempActive, $listenActive, $replaceBackup, $true)
        } else {
            [IO.File]::Move($tempActive, $listenActive)
        }
    } finally {
        if (Test-Path -LiteralPath $tempActive) { Remove-Item -LiteralPath $tempActive -Force -ErrorAction SilentlyContinue }
        if (Test-Path -LiteralPath $replaceBackup) { Remove-Item -LiteralPath $replaceBackup -Force -ErrorAction SilentlyContinue }
    }

    $webService = Get-Service -Name "LishoufuWeb" -ErrorAction SilentlyContinue
    $useWebService = $null -ne $webService -and $webService.Status -eq "Running"
    $running = $useWebService -or
        ($null -ne (Get-Process -Name nginx -ErrorAction SilentlyContinue))
    $test = Invoke-Nginx $NginxRoot $NginxExe @("-t")
    if ($test.ExitCode -ne 0) {
        if ($hadActive) { Copy-Item -LiteralPath $listenBackup -Destination $listenActive -Force }
        throw "nginx -t failed after switch (exit $($test.ExitCode)): $($test.Output)"
    }

    $reloadOutput = ""
    if ($useWebService) {
        try {
            Restart-NginxService "LishoufuWeb" $TimeoutSeconds
            $reloadOutput = "service-restarted"
        } catch {
            if ($hadActive) { Copy-Item -LiteralPath $listenBackup -Destination $listenActive -Force }
            try { Restart-NginxService "LishoufuWeb" $TimeoutSeconds } catch {}
            throw "LishoufuWeb restart failed: $($_.Exception.Message)"
        }
    } elseif ($running) {
        $reload = Invoke-Nginx $NginxRoot $NginxExe @("-s", "reload")
        $reloadOutput = $reload.Output
        if ($reload.ExitCode -ne 0) {
            if ($hadActive) { Copy-Item -LiteralPath $listenBackup -Destination $listenActive -Force }
            Invoke-Nginx $NginxRoot $NginxExe @("-s", "reload") | Out-Null
            throw "nginx reload failed (exit $($reload.ExitCode)): $($reload.Output)"
        }
    }

    $verified = $false
    $observed = @()
    if ($running) {
        $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
        while ((Get-Date) -lt $deadline) {
            $observed = @(Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue |
                Select-Object -ExpandProperty LocalAddress -Unique)
            if ($observed -contains $expectedAddress) { $verified = $true; break }
            Start-Sleep -Milliseconds 250
        }
        if (-not $verified) {
            if ($hadActive) { Copy-Item -LiteralPath $listenBackup -Destination $listenActive -Force }
            if ($useWebService) {
                try { Restart-NginxService "LishoufuWeb" $TimeoutSeconds } catch {}
            } else {
                Invoke-Nginx $NginxRoot $NginxExe @("-s", "reload") | Out-Null
            }
            throw "listener $expectedAddress`:$Port not observed after reload (saw: $($observed -join ','))"
        }
    }

    $activeText = (Get-Content -LiteralPath $listenActive -Raw).Trim()
    Write-SwitchAudit $auditLog $true $Mode $Port "active=$activeText; running=$running; verified=$verified"
    $result = [ordered]@{
        ok = $true
        mode = $Mode
        port = $Port
        expectedAddress = $expectedAddress
        running = $running
        verified = $verified
        activeListen = $activeText
        nginxTest = $test.Output
        reload = $reloadOutput
    }
    Write-Host ("NGINX_LISTEN_OK " + (ConvertTo-Json -InputObject $result -Compress))
    exit 0
} catch {
    $message = $_.Exception.Message
    if ($auditLog -ne "") { Write-SwitchAudit $auditLog $false $Mode $Port $message }
    [Console]::Error.WriteLine("NGINX_LISTEN_FAIL " + $message)
    exit 1
}
