param(
    [string]$InstallRoot = "C:\Lishoufu"
)

$ErrorActionPreference = "Stop"
$installRoot = [IO.Path]::GetFullPath($InstallRoot).TrimEnd("\")
$requiredRoot = [IO.Path]::GetFullPath("C:\Lishoufu").TrimEnd("\")
if (-not $installRoot.Equals($requiredRoot, [StringComparison]::OrdinalIgnoreCase)) {
    throw "Refusing to uninstall an unexpected path: $installRoot"
}

$dataRoot = "C:\ProgramData\Lishoufu"
$logDir = Join-Path $dataRoot "diagnostics"
if (Test-Path -LiteralPath $logDir) {
    $logPath = Join-Path $logDir "uninstall-old.log"
} else {
    $logPath = Join-Path $env:TEMP "Lishoufu-uninstall-old.log"
}

function Write-Log([string]$Message) {
    $line = "$(Get-Date -Format o) $Message"
    Add-Content -LiteralPath $logPath -Value $line -Encoding UTF8
    Write-Host $line
}

function Remove-DirectorySafely([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return }
    $item = Get-Item -LiteralPath $Path -Force -ErrorAction Stop
    if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
        & cmd.exe /c rmdir "$Path"
        if ($LASTEXITCODE -ne 0) { throw "Cannot remove reparse point: $Path" }
    } else {
        [IO.Directory]::Delete($Path, $true)
    }
    Write-Log "REMOVED_DIR $Path"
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

    # Inno uninstallers bootstrap a temporary copy and can return from the
    # original process before the copied uninstaller has removed unins000.exe.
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
        Write-Log "REMOVE_FALLBACK_SERVICE $name"
        Stop-Service -Name $name -Force -ErrorAction SilentlyContinue
        & sc.exe delete $name | Out-Null
    }
}

function Remove-BackupTask {
    $task = Get-ScheduledTask -TaskName "LishoufuDailyBackup" -TaskPath "\" -ErrorAction SilentlyContinue
    if ($null -ne $task) {
        Write-Log "REMOVE_BACKUP_TASK LishoufuDailyBackup"
        Unregister-ScheduledTask -TaskName "LishoufuDailyBackup" -TaskPath "\" -Confirm:$false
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
            if (($props.DisplayName -eq "Lishoufu Offline") -or
                ([string]$props.InstallLocation).TrimEnd("\").Equals($installRoot, [StringComparison]::OrdinalIgnoreCase)) {
                Write-Log "REMOVE_REGISTRY_ENTRY $($_.PSPath)"
                Remove-Item -LiteralPath $_.PSPath -Recurse -Force
            }
        }
    }
}

try {
    Write-Log "BEGIN installRoot=$installRoot dataRoot=$dataRoot"

    Invoke-OldUninstaller
    Remove-BackupTask
    Remove-LishoufuServices
    Remove-StaleUninstallEntries

    foreach ($relative in @("server", "cashier", "web", "prereq")) {
        Remove-DirectorySafely (Join-Path $installRoot $relative)
    }

    if (Test-Path -LiteralPath $installRoot) {
        Get-ChildItem -LiteralPath $installRoot -Force -ErrorAction SilentlyContinue |
            Where-Object { $_.Name -match '^(unins\d+\.(exe|dat)|离线版安装使用说明-.*\.txt)$' } |
            ForEach-Object {
                Remove-Item -LiteralPath $_.FullName -Force
                Write-Log "REMOVED_FILE $($_.FullName)"
            }

        $remaining = @(Get-ChildItem -LiteralPath $installRoot -Force -ErrorAction SilentlyContinue)
        if ($remaining.Count -eq 0) {
            [IO.Directory]::Delete($installRoot, $false)
            Write-Log "REMOVED_EMPTY_ROOT $installRoot"
        } else {
            Write-Log "ROOT_LEFTOVER $installRoot items=$($remaining.Name -join ',')"
        }
    }

    $services = @(Get-Service -Name "Lishoufu*" -ErrorAction SilentlyContinue)
    if ($services.Count -gt 0) {
        throw "Lishoufu services still exist: $($services.Name -join ',')"
    }

    Write-Log "PROGRAMDATA_PRESERVED $dataRoot"
    Write-Log "UNINSTALL_OLD_OK"
    exit 0
} catch {
    Write-Log "UNINSTALL_OLD_FAIL $($_.Exception.Message)"
    Write-Error $_.Exception.Message
    exit 1
}
