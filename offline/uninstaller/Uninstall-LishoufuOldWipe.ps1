param(
    [string]$InstallRoot = "C:\Lishoufu",
    [string]$DataRoot = "C:\ProgramData\Lishoufu"
)

$ErrorActionPreference = "Stop"
$installRoot = [IO.Path]::GetFullPath($InstallRoot).TrimEnd("\")
$dataRoot = [IO.Path]::GetFullPath($DataRoot).TrimEnd("\")
$expectedInstall = [IO.Path]::GetFullPath("C:\Lishoufu").TrimEnd("\")
$expectedData = [IO.Path]::GetFullPath("C:\ProgramData\Lishoufu").TrimEnd("\")
if (-not $installRoot.Equals($expectedInstall, [StringComparison]::OrdinalIgnoreCase) -or
    -not $dataRoot.Equals($expectedData, [StringComparison]::OrdinalIgnoreCase)) {
    throw "Refusing to wipe unexpected paths: install=$installRoot data=$dataRoot"
}

$logPath = "C:\Windows\Temp\Lishoufu-uninstall-old-wipe.log"
New-Item -ItemType Directory -Force -Path (Split-Path -Parent $logPath) | Out-Null

function Write-Log([string]$Message) {
    $line = "$(Get-Date -Format o) $Message"
    Add-Content -LiteralPath $logPath -Value $line -Encoding UTF8
    Write-Host $line
}

function Remove-PathCompletely([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) {
        Write-Log "ALREADY_ABSENT $Path"
        return
    }
    $item = Get-Item -LiteralPath $Path -Force -ErrorAction Stop
    if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
        & cmd.exe /c rmdir "$Path"
        if ($LASTEXITCODE -ne 0) { throw "Cannot remove reparse point: $Path" }
        Write-Log "REMOVED_REPARSE_POINT $Path"
        return
    }

    try {
        [IO.Directory]::Delete($Path, $true)
    } catch {
        Write-Log "REMOVE_RETRY_WITH_ACL $Path $($_.Exception.Message)"
        & takeown.exe /F $Path /R /A /D Y | Out-Null
        & icacls.exe $Path /inheritance:r /grant:r "*S-1-5-32-544:(OI)(CI)F" /T /C /Q | Out-Null
        Get-ChildItem -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue |
            ForEach-Object {
                try { $_.Attributes = [IO.FileAttributes]::Normal } catch {}
            }
        [IO.Directory]::Delete($Path, $true)
    }
    if (Test-Path -LiteralPath $Path) {
        throw "Path still exists after removal: $Path"
    }
    Write-Log "REMOVED_PATH $Path"
}

function Invoke-OldUninstaller {
    $uninstaller = Join-Path $installRoot "unins000.exe"
    if (-not (Test-Path -LiteralPath $uninstaller)) {
        Write-Log "OLD_UNINSTALLER_MISSING $uninstaller"
        return
    }
    Write-Log "RUN_OLD_UNINSTALLER $uninstaller"
    $process = Start-Process -FilePath $uninstaller -ArgumentList @(
        "/VERYSILENT", "/SUPPRESSMSGBOXES", "/NORESTART"
    ) -PassThru -Wait -WindowStyle Hidden
    Write-Log "OLD_UNINSTALLER_BOOTSTRAP_EXIT $($process.ExitCode)"

    $deadline = [DateTime]::UtcNow.AddMinutes(3)
    while ((Test-Path -LiteralPath $uninstaller) -and [DateTime]::UtcNow -lt $deadline) {
        Start-Sleep -Milliseconds 500
    }
    if (Test-Path -LiteralPath $uninstaller) {
        Write-Log "OLD_UNINSTALLER_WAIT_TIMEOUT $uninstaller"
    }
}

function Remove-LishoufuServices {
    foreach ($name in @("LishoufuPrintWorker", "LishoufuSvc", "LishoufuWeb", "LishoufuPHP", "LishoufuMySQL")) {
        $service = Get-Service -Name $name -ErrorAction SilentlyContinue
        if ($null -eq $service) { continue }
        Write-Log "REMOVE_SERVICE $name"
        Stop-Service -Name $name -Force -ErrorAction SilentlyContinue
        & sc.exe delete $name | Out-Null
    }

    $deadline = [DateTime]::UtcNow.AddSeconds(60)
    do {
        $remaining = @(Get-Service -Name "Lishoufu*" -ErrorAction SilentlyContinue)
        if ($remaining.Count -eq 0) { break }
        Start-Sleep -Milliseconds 500
    } while ([DateTime]::UtcNow -lt $deadline)
    if (@(Get-Service -Name "Lishoufu*" -ErrorAction SilentlyContinue).Count -gt 0) {
        throw "Lishoufu services still exist"
    }
}

function Remove-BackupTask {
    foreach ($taskPath in @("\", "\Lishoufu\")) {
        $task = Get-ScheduledTask -TaskName "LishoufuDailyBackup" -TaskPath $taskPath -ErrorAction SilentlyContinue
        if ($null -ne $task) {
            Write-Log "REMOVE_BACKUP_TASK $taskPath"
            Unregister-ScheduledTask -TaskName "LishoufuDailyBackup" -TaskPath $taskPath -Confirm:$false
        }
    }
}

function Remove-StaleUninstallEntries {
    foreach ($base in @(
        "HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall",
        "HKLM:\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall"
    )) {
        if (-not (Test-Path $base)) { continue }
        Get-ChildItem $base -ErrorAction SilentlyContinue | ForEach-Object {
            $props = Get-ItemProperty $_.PSPath -ErrorAction SilentlyContinue
            $installLocation = ([string]$props.InstallLocation).TrimEnd("\")
            if (($props.DisplayName -eq "Lishoufu Offline") -or
                $installLocation.Equals($installRoot, [StringComparison]::OrdinalIgnoreCase)) {
                Write-Log "REMOVE_REGISTRY_ENTRY $($_.PSPath)"
                Remove-Item -LiteralPath $_.PSPath -Recurse -Force
            }
        }
    }
}

try {
    Write-Log "BEGIN_WIPE installRoot=$installRoot dataRoot=$dataRoot"

    Invoke-OldUninstaller
    Remove-BackupTask
    Remove-LishoufuServices
    Remove-StaleUninstallEntries

    # The uploads junction points into ProgramData. Remove the link first so
    # recursive cleanup cannot unexpectedly traverse outside the install root.
    $uploadsJunction = Join-Path $installRoot "server\backend\web\uploads"
    $uploadsItem = Get-Item -LiteralPath $uploadsJunction -Force -ErrorAction SilentlyContinue
    if ($null -ne $uploadsItem -and
        (($uploadsItem.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0)) {
        & cmd.exe /c rmdir "$uploadsJunction"
        if ($LASTEXITCODE -ne 0) { throw "Cannot remove uploads junction: $uploadsJunction" }
        Write-Log "REMOVED_UPLOADS_JUNCTION $uploadsJunction"
    }

    Remove-PathCompletely $installRoot
    Remove-PathCompletely $dataRoot

    if (Test-Path -LiteralPath $installRoot) { throw "Install root still exists: $installRoot" }
    if (Test-Path -LiteralPath $dataRoot) { throw "Data root still exists: $dataRoot" }
    if (@(Get-Service -Name "Lishoufu*" -ErrorAction SilentlyContinue).Count -gt 0) {
        throw "Lishoufu services still exist"
    }

    Write-Log "WIPE_OLD_OK"
    exit 0
} catch {
    Write-Log "WIPE_OLD_FAIL $($_.Exception.Message)"
    Write-Error $_.Exception.Message
    exit 1
}
