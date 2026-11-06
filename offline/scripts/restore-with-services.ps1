<#
.SYNOPSIS
Controlled OFF-06 restore entry.

Sets backups\maintenance.flag, stops and verifies LishoufuWeb, LishoufuPHP
(PHP-CGI), LishoufuPrintWorker and LishoufuSvc are stopped, then runs the
restore core. On success, failure or rollback it restarts exactly the services
that were originally running and removes the flag. MySQL remains running.

The restore core refuses to run while any of those services is online, and
requires this wrapper's maintenance token when the services are installed.

Use restore-instance.php --recover-only through this wrapper as well; it stops
the same services around crash recovery.

Test-only switches: -ServiceHelper and -RestoreScript. Production uses
Get-Service/Stop-Service/Start-Service and the installed restore-instance.php.
#>
param(
    [Parameter(Mandatory = $true)][string]$InstallRoot,
    [string]$DataRoot = "C:\ProgramData\Lishoufu",
    [string]$Container = "",
    [string]$RecoveryPassphraseFile = "",
    [string]$VendorRecipientFile = "",
    [string]$VendorPublicKeysFile = "",
    [string]$VendorRecoveryPrivateKeyFile = "",
    [ValidateSet("auto", "same", "new")][string]$Mode = "auto",
    [string]$TargetDb = "",
    [string]$DbUser = "",
    [string]$DbPass = "",
    [switch]$RecoverOnly,
    [switch]$Json,
    [string]$ServiceHelper = "",
    [int]$ServiceTimeoutSeconds = 30,
    [string]$RestoreScript = "",
    [string]$PhpExe = "",
    [string]$PhpIni = ""
)

$ErrorActionPreference = "Stop"

function Write-Utf8([string]$Path, [string]$Text) {
    $parent = Split-Path -Parent $Path
    if ($parent -and -not (Test-Path -LiteralPath $parent)) {
        New-Item -ItemType Directory -Force -Path $parent | Out-Null
    }
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}

function Read-Json([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return $null }
    try { return [IO.File]::ReadAllText($Path, [Text.Encoding]::UTF8) | ConvertFrom-Json } catch { return $null }
}

function Invoke-ServiceHelper([string]$Action, [string]$Name) {
    if ($ServiceHelper -eq "") { return $null }
    $line = "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$ServiceHelper`" -Action $Action -Name `"$Name`""
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = "powershell.exe"; $psi.Arguments = $line; $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
    if ($code -ne 0) { throw "service helper failed for $Name ($Action): $err" }
    try { return ($out.Trim() | ConvertFrom-Json) } catch { throw "service helper returned invalid JSON for $Name" }
}

function Get-ServiceState([string]$Name) {
    if ($ServiceHelper -ne "") {
        $r = Invoke-ServiceHelper "State" $Name
        return [string]$r.status
    }
    $svc = Get-Service -Name $Name -ErrorAction SilentlyContinue
    if ($null -eq $svc) { return "Missing" }
    return [string]$svc.Status
}

function Wait-ServiceState([string]$Name, [string[]]$Wanted, [int]$TimeoutSeconds = 30) {
    if ($TimeoutSeconds -le 0) { $TimeoutSeconds = 30 }
    $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
    while ((Get-Date) -lt $deadline) {
        $state = Get-ServiceState $Name
        if ($Wanted -contains $state) { return $state }
        Start-Sleep -Milliseconds 300
    }
    return (Get-ServiceState $Name)
}

function Stop-OneService([string]$Name) {
    $before = Get-ServiceState $Name
    if ($before -eq "Missing" -or $before -eq "Stopped") { return $before }
    if ($ServiceHelper -ne "") {
        Invoke-ServiceHelper "Stop" $Name | Out-Null
    } else {
        Stop-Service -Name $Name -Force -ErrorAction Stop
    }
    return (Wait-ServiceState $Name @("Stopped") $ServiceTimeoutSeconds)
}

function Start-OneService([string]$Name) {
    $before = Get-ServiceState $Name
    if ($before -eq "Missing" -or $before -eq "Running") { return $before }
    if ($ServiceHelper -ne "") {
        Invoke-ServiceHelper "Start" $Name | Out-Null
    } else {
        Start-Service -Name $Name -ErrorAction Stop
    }
    return (Wait-ServiceState $Name @("Running") $ServiceTimeoutSeconds)
}

function Invoke-RestoreCore([string]$Script, [string[]]$Arguments) {
    $line = @("-c", "`"$PhpIni`"", "`"$Script`"") + $Arguments
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $PhpExe; $psi.Arguments = ($line -join " "); $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out.Trim(); Stderr = $err.Trim() }
}

$InstallRoot = [IO.Path]::GetFullPath($InstallRoot).TrimEnd('\', '/')
$DataRoot = [IO.Path]::GetFullPath($DataRoot).TrimEnd('\', '/')
$BackupsDir = Join-Path $DataRoot "backups"
New-Item -ItemType Directory -Force -Path $BackupsDir | Out-Null
$FlagPath = Join-Path $BackupsDir "maintenance.flag"
$ControlLockPath = Join-Path $BackupsDir "restore-control.lock"

if ($PhpExe -eq "") { $PhpExe = Join-Path $InstallRoot "server\php\php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $InstallRoot "server\php\php.ini" }
if ($RestoreScript -eq "") {
    $RestoreScript = Join-Path $InstallRoot "server\scripts\restore-instance.php"
    if (-not (Test-Path -LiteralPath $RestoreScript)) { $RestoreScript = Join-Path $PSScriptRoot "restore-instance.php" }
}
foreach ($required in @($PhpExe, $PhpIni, $RestoreScript)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}

function New-FlagAtomically([string]$Path, $Value) {
    $tmp = "$Path.tmp-" + [guid]::NewGuid().ToString("N")
    Write-Utf8 $tmp (($Value | ConvertTo-Json -Depth 10) + "`n")
    try {
        # Two-argument File.Move is create-new semantics: it throws if the
        # destination exists. Never Test-Path+overwrite a flag.
        [IO.File]::Move($tmp, $Path)
    } catch {
        Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue
        throw "maintenance.flag already exists or cannot be created; inspect $BackupsDir"
    }
}

function Set-FlagAtomically([string]$Path, $Value) {
    $tmp = "$Path.tmp-" + [guid]::NewGuid().ToString("N")
    Write-Utf8 $tmp (($Value | ConvertTo-Json -Depth 10) + "`n")
    try {
        [IO.File]::Replace($tmp, $Path, $null)
    } catch {
        # The wrapper still owns the control lock; a direct write is safer than
        # losing the restart-failure diagnostics.
        Write-Utf8 $Path (($Value | ConvertTo-Json -Depth 10) + "`n")
        Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue
    }
}

# The control lock is acquired before reading service state, creating the flag
# or invoking the core, and is held until the original services are back and
# the flag has been removed or annotated with restart failures.
$controlLock = $null
try {
    $controlLock = [IO.File]::Open($ControlLockPath, [IO.FileMode]::OpenOrCreate,
        [IO.FileAccess]::ReadWrite, [IO.FileShare]::None)
} catch {
    [Console]::Error.WriteLine("RESTORE_CONTROL_BUSY another restore wrapper holds $ControlLockPath")
    exit 2
}

$services = @("LishoufuWeb", "LishoufuPHP", "LishoufuPrintWorker", "LishoufuSvc")
$startOrder = @("LishoufuPHP", "LishoufuWeb", "LishoufuSvc", "LishoufuPrintWorker")
$beforeStates = [ordered]@{}
$originallyRunning = @()
$token = [guid]::NewGuid().ToString("N")
$flag = [ordered]@{
    version = 1
    token = $token
    startedAt = (Get-Date).ToString("o")
    wrapperPid = $PID
    installRoot = $InstallRoot
    dataRoot = $DataRoot
    servicesBefore = $beforeStates
    originallyRunning = $originallyRunning
    servicesStopped = $false
}
$flagCreated = $false
$coreResult = $null
$stopFailure = $null
$serviceFailure = $null
$restartErrors = @()

try {
    if ([IO.File]::Exists($FlagPath)) {
        throw "maintenance.flag already exists; inspect $BackupsDir and remove it before retrying"
    }

    foreach ($name in $services) { $beforeStates[$name] = Get-ServiceState $name }
    $unsupported = @($services | Where-Object { @("Running", "Stopped", "Missing") -notcontains $beforeStates[$_] })
    if ($unsupported.Count -gt 0) {
        $details = ($unsupported | ForEach-Object { "$_=$($beforeStates[$_])" }) -join ", "
        throw "unsupported service state before restore: $details"
    }
    $originallyRunning = @($services | Where-Object { $beforeStates[$_] -eq "Running" })
    $flag.originallyRunning = $originallyRunning
    New-FlagAtomically $FlagPath $flag
    $flagCreated = $true

    try {
        foreach ($name in $services) {
            $state = Stop-OneService $name
            if (@("Stopped", "Missing") -notcontains $state) {
                $stopFailure = "$name did not reach Stopped (state=$state)"
                break
            }
        }
        if ($null -eq $stopFailure) {
            $bad = @($services | Where-Object { @("Stopped", "Missing") -notcontains (Get-ServiceState $_) })
            if ($bad.Count -gt 0) { $stopFailure = "services are not fully stopped: $($bad -join ', ')" }
        }
        if ($null -ne $stopFailure) {
            throw "restore refused: $stopFailure"
        }

        $flag.servicesStopped = $true
        $flag.servicesAfterStop = [ordered]@{}
        foreach ($name in $services) { $flag.servicesAfterStop[$name] = Get-ServiceState $name }
        Set-FlagAtomically $FlagPath $flag

        $arguments = @(
            "--install-root=`"$InstallRoot`"", "--data-root=`"$DataRoot`"",
            "--maintenance-token=$token"
        )
        if ($Container -ne "") { $arguments += "--container=`"$Container`"" }
        if ($RecoveryPassphraseFile -ne "") { $arguments += "--recovery-passphrase-file=`"$RecoveryPassphraseFile`"" }
        if ($VendorRecipientFile -ne "") { $arguments += "--vendor-recipient-file=`"$VendorRecipientFile`"" }
        if ($VendorPublicKeysFile -ne "") { $arguments += "--vendor-public-keys-file=`"$VendorPublicKeysFile`"" }
        if ($VendorRecoveryPrivateKeyFile -ne "") { $arguments += "--vendor-recovery-private-key-file=`"$VendorRecoveryPrivateKeyFile`"" }
        if ($Mode -ne "auto") { $arguments += "--mode=$Mode" }
        if ($TargetDb -ne "") { $arguments += "--target-db=`"$TargetDb`"" }
        if ($DbUser -ne "") { $arguments += "--db-user=`"$DbUser`"" }
        if ($DbPass -ne "") { $arguments += "--db-pass=`"$DbPass`"" }
        if ($RecoverOnly) { $arguments += "--recover-only" }
        if ($Json) { $arguments += "--json" }

        $coreResult = Invoke-RestoreCore $RestoreScript $arguments
    } catch {
        $stopFailure = if ($null -ne $stopFailure) { $stopFailure } else { $_.Exception.Message }
    }
} catch {
    if ($null -eq $stopFailure) { $stopFailure = $_.Exception.Message }
} finally {
    if ($flagCreated) {
        foreach ($name in $startOrder) {
            if ($originallyRunning -notcontains $name) { continue }
            try {
                $state = Start-OneService $name
                if ($state -ne "Running") { $restartErrors += "$name=$state" }
            } catch {
                $restartErrors += "$name=$($_.Exception.Message)"
            }
        }
        # Verify every service is back to its exact pre-restore state, not just
        # the ones this wrapper started.
        foreach ($name in $services) {
            try {
                $actual = Get-ServiceState $name
                $expected = [string]$beforeStates[$name]
                if ($expected -eq "Running" -and $actual -ne "Running") { $restartErrors += "$name expected Running actual=$actual" }
                elseif ($expected -eq "Stopped" -and $actual -ne "Stopped") { $restartErrors += "$name expected Stopped actual=$actual" }
                elseif ($expected -eq "Missing" -and $actual -ne "Missing") { $restartErrors += "$name expected Missing actual=$actual" }
            } catch {
                $restartErrors += "$name state check failed: $($_.Exception.Message)"
            }
        }
        if ($restartErrors.Count -gt 0) {
            $flag.restartFailed = $true
            $flag.restartErrors = @($restartErrors)
            $flag.originallyRunning = $originallyRunning
            $flag.servicesBefore = $beforeStates
            $flag.servicesAfterRestart = [ordered]@{}
            foreach ($name in $services) {
                try { $flag.servicesAfterRestart[$name] = Get-ServiceState $name } catch { $flag.servicesAfterRestart[$name] = "Unknown" }
            }
            $flag.coreExitCode = if ($null -ne $coreResult) { $coreResult.ExitCode } else { $null }
            $flag.restartFailedAt = (Get-Date).ToString("o")
            try { Set-FlagAtomically $FlagPath $flag } catch { }
            $serviceFailure = "service restart failed: $($restartErrors -join '; ')"
        } else {
            Remove-Item -LiteralPath $FlagPath -Force -ErrorAction SilentlyContinue
        }
    }
    if ($null -ne $controlLock) {
        $controlLock.Dispose()
        $controlLock = $null
    }
}

if ($null -ne $coreResult) {
    if ($coreResult.Stdout -ne "") { Write-Output $coreResult.Stdout }
    if ($coreResult.Stderr -ne "") { [Console]::Error.WriteLine($coreResult.Stderr) }
}
if ($null -ne $serviceFailure) {
    [Console]::Error.WriteLine("RESTORE_SERVICE_FAIL $serviceFailure")
    exit 2
}
if ($null -ne $stopFailure) {
    [Console]::Error.WriteLine("RESTORE_SERVICE_FAIL $stopFailure")
    exit 2
}
if ($null -eq $coreResult) {
    [Console]::Error.WriteLine("RESTORE_SERVICE_FAIL restore core did not run")
    exit 2
}
exit $coreResult.ExitCode
