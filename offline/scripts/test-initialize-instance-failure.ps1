<#
.SYNOPSIS
Failure-injection test for offline/scripts/initialize-instance.php (OFF-03).

Injects a migration SHA mismatch and asserts:
  * the initializer exits 2 and writes OFF-03_FAIL (not an uncaught exception);
  * no install report is left behind, including a pre-existing stale report;
  * the temporary mysqld process and its TCP port are gone;
Then restores the pristine manifest, proves a clean reinstall succeeds on the
same data root, and exercises the forced-kill fallback with a stub mysqladmin
that fails only the shutdown command.

The test uses the staged runtime (offline/staging) but a fake install root and
test-only data root under work/, so it never touches C:\Lishoufu or
C:\ProgramData\Lishoufu.
#>
param(
    [string]$OutDir = "",
    [int]$Port = 3319,
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$SourceRoot = "",
    [string]$InitScript = ""
)

$ErrorActionPreference = "Stop"

# The force-kill scenario builds a console stub with Add-Type -OutputAssembly,
# which only works under Windows PowerShell 5.1. Gate here, before any MySQL
# run or compilation: on PowerShell 7 re-launch with powershell.exe, and if
# that is not possible fail immediately with the exact command to use.
$isWindowsPowerShell51 = (
    $PSVersionTable.PSEdition -eq "Desktop" -and
    [int]$PSVersionTable.PSVersion.Major -eq 5 -and
    [int]$PSVersionTable.PSVersion.Minor -ge 1
)
if (-not $isWindowsPowerShell51) {
    $windowsPowerShell = Join-Path $env:SystemRoot "System32\WindowsPowerShell\v1.0\powershell.exe"
    $manualCommand = "`"$windowsPowerShell`" -NoProfile -ExecutionPolicy Bypass -File `"$PSCommandPath`""
    if ($env:OFF03_FAILURE_INJECTION_RELAUNCH -eq "1" -or -not (Test-Path -LiteralPath $windowsPowerShell)) {
        throw "This test requires Windows PowerShell 5.1; current host is $($PSVersionTable.PSEdition) $($PSVersionTable.PSVersion). Run: $manualCommand"
    }

    # Resolve relative path arguments here: the child process inherits the OS
    # working directory, which PowerShell's Set-Location does not update.
    $basePath = $PWD.ProviderPath
    if ([string]::IsNullOrWhiteSpace($basePath)) { $basePath = [Environment]::CurrentDirectory }
    $forward = [ordered]@{}
    foreach ($name in @("OutDir", "PhpExe", "PhpIni", "SourceRoot", "InitScript")) {
        if ($PSBoundParameters.ContainsKey($name) -and -not [string]::IsNullOrWhiteSpace([string]$PSBoundParameters[$name])) {
            $value = [string]$PSBoundParameters[$name]
            if (-not [IO.Path]::IsPathRooted($value)) { $value = Join-Path $basePath $value }
            $forward[$name] = [IO.Path]::GetFullPath($value)
        }
    }
    if ($PSBoundParameters.ContainsKey("Port")) { $forward["Port"] = [string]$Port }

    $nativeArgs = @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", $PSCommandPath)
    foreach ($name in $forward.Keys) {
        $nativeArgs += "-$name"
        $nativeArgs += $forward[$name]
    }

    Write-Host "Windows PowerShell 5.1 required; current host is $($PSVersionTable.PSEdition) $($PSVersionTable.PSVersion). Relaunching with $windowsPowerShell"
    $env:OFF03_FAILURE_INJECTION_RELAUNCH = "1"
    try {
        & $windowsPowerShell @nativeArgs
        $relaunchExitCode = $LASTEXITCODE
    } finally {
        Remove-Item Env:\OFF03_FAILURE_INJECTION_RELAUNCH -ErrorAction SilentlyContinue
    }
    if ($null -eq $relaunchExitCode) { $relaunchExitCode = 1 }
    exit $relaunchExitCode
}

$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-03-2026-10-31/failure-injection" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $RepoRoot "offline/staging/server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $RepoRoot "offline/staging/server/php/php.ini" }
if ($SourceRoot -eq "") { $SourceRoot = Join-Path $RepoRoot "offline/staging" }
if ($InitScript -eq "") { $InitScript = Join-Path $RepoRoot "offline/scripts/initialize-instance.php" }

$InstallRoot = Join-Path $OutDir "install"
$DataRoot = Join-Path $OutDir "data"
$MigrationSource = Join-Path $SourceRoot "server/migrations"
$UploadsJunction = Join-Path $InstallRoot "server/backend/web/uploads"
$MeSid = ([Security.Principal.WindowsIdentity]::GetCurrent()).User.Value

$failures = New-Object System.Collections.Generic.List[string]
$results = [ordered]@{}

function Assert-True([string]$Name, [bool]$Condition, [string]$Detail = "") {
    $script:results[$Name] = [ordered]@{ pass = $Condition; detail = $Detail }
    if (-not $Condition) { $script:failures.Add("$Name $Detail") }
}

function Test-PortListening([int]$Port) {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $iar = $client.BeginConnect("127.0.0.1", $Port, $null, $null)
        if (-not $iar.AsyncWaitHandle.WaitOne(500)) { return $false }
        $client.EndConnect($iar)
        return $true
    } catch {
        return $false
    } finally {
        $client.Close()
    }
}

function Wait-PortClosed([int]$Port, [int]$TimeoutMs = 5000) {
    $deadline = [DateTime]::UtcNow.AddMilliseconds($TimeoutMs)
    while ([DateTime]::UtcNow -lt $deadline) {
        if (-not (Test-PortListening $Port)) { return $true }
        Start-Sleep -Milliseconds 200
    }
    return -not (Test-PortListening $Port)
}

function Get-MysqldIds {
    @(Get-Process -Name mysqld -ErrorAction SilentlyContinue | Select-Object -ExpandProperty Id)
}

function Get-MysqldForDataRoot([string]$DataRoot) {
    @(Get-CimInstance Win32_Process -Filter "Name='mysqld.exe'" -ErrorAction SilentlyContinue |
        Where-Object { $_.CommandLine -and $_.CommandLine.IndexOf($DataRoot, [StringComparison]::OrdinalIgnoreCase) -ge 0 })
}

function Remove-Junction([string]$Path) {
    if (Test-Path -LiteralPath $Path) {
        # cmd rmdir removes a junction itself; Remove-Item -Recurse could follow it.
        & cmd.exe /c rmdir "`"$Path`"" | Out-Null
    }
}

function Grant-TestDataRootAccess([string]$DataRoot) {
    if (-not (Test-Path -LiteralPath $DataRoot)) { return }
    # The license directory is locked to SYSTEM/Administrators by the
    # initializer. As owner, the test harness can restore its own ACE first.
    & "$env:SystemRoot\System32\icacls.exe" (Join-Path $DataRoot "license") /grant "*$($MeSid):(OI)(CI)F" /C /Q 2>$null | Out-Null
    # Inheritable access next; it reaches every child that still inherits.
    & "$env:SystemRoot\System32\icacls.exe" $DataRoot /grant "*$($MeSid):(OI)(CI)F" /T /C /Q 2>$null | Out-Null
    # Secret files were created with /inheritance:r and therefore need an
    # explicit ACE before the test harness can delete them.
    foreach ($relative in @(
        "config\offline.env", "config\mysql-root.txt", "config\server.json",
        "config\installation.json", "config\admin-initial-password.txt",
        "license\clock.key", "license\clock.state"
    )) {
        $path = Join-Path $DataRoot $relative
        if (Test-Path -LiteralPath $path) {
            & "$env:SystemRoot\System32\icacls.exe" $path /grant "*$($MeSid):F" /Q 2>$null | Out-Null
        }
    }
}

function Remove-TestTree([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return }
    Remove-Junction (Join-Path $Path "install/server/backend/web/uploads")
    Remove-Junction (Join-Path $Path "install-force/server/backend/web/uploads")
    Grant-TestDataRootAccess (Join-Path $Path "data")
    Grant-TestDataRootAccess (Join-Path $Path "data-force")
    Remove-Item -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue
}

function Read-Text([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return "" }
    return [IO.File]::ReadAllText($Path, [Text.Encoding]::UTF8)
}

function New-HardlinkTree([string]$Source, [string]$Destination) {
    New-Item -ItemType Directory -Force -Path $Destination | Out-Null
    foreach ($item in Get-ChildItem -LiteralPath $Source -Force) {
        if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) {
            throw "refusing to mirror reparse point: $($item.FullName)"
        }
        $target = Join-Path $Destination $item.Name
        if ($item.PSIsContainer) {
            New-HardlinkTree $item.FullName $target
        } else {
            New-Item -ItemType HardLink -Path $target -Target $item.FullName | Out-Null
        }
    }
}

function Invoke-Initializer(
    [string]$Tag, [string]$InstallRootForRun, [string]$DataRootForRun,
    [string]$SourceRootForRun, [string]$MigrationsDir, [string]$ReportPath
) {
    $stdout = Join-Path $OutDir "$Tag.stdout.log"
    $stderr = Join-Path $OutDir "$Tag.stderr.log"
    $phpArgs = @(
        "-c", $PhpIni, $InitScript,
        "--install-root=$InstallRootForRun",
        "--data-root=$DataRootForRun",
        "--source-root=$SourceRootForRun",
        "--migrations-dir=$MigrationsDir",
        "--license-public-keys-file=$licenseKeysFile",
        "--mysql-port=$Port",
        "--shop-name=FailureInjectionShop",
        "--shop-code=SH-FAIL",
        "--admin-no=ADMIN",
        "--admin-name=Admin",
        "--admin-password=FailureInjection1!",
        "--lan-ip=192.168.50.10",
        "--http-port=8081",
        "--report=$ReportPath"
    )
    $p = Start-Process -FilePath $PhpExe -ArgumentList $phpArgs -PassThru -Wait -NoNewWindow `
        -RedirectStandardOutput $stdout -RedirectStandardError $stderr
    return [pscustomobject]@{ ExitCode = $p.ExitCode; StdoutPath = $stdout; StderrPath = $stderr; Stdout = (Read-Text $stdout); Stderr = (Read-Text $stderr) }
}

# --- preconditions ---------------------------------------------------------
foreach ($required in @($PhpExe, $PhpIni, $InitScript, $MigrationSource)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
if (Test-PortListening $Port) { throw "test port $Port is already listening; refusing to run" }

Remove-TestTree $OutDir
New-Item -ItemType Directory -Force -Path $OutDir, $InstallRoot | Out-Null
New-Item -ItemType Directory -Force -Path (Join-Path $InstallRoot "server/backend/web") | Out-Null
$results["testPort"] = $Port
$results["dataRoot"] = $DataRoot
$results["sourceRoot"] = $SourceRoot
$results["initScript"] = $InitScript
$results["initScriptSha256"] = (Get-FileHash -Algorithm SHA256 $InitScript).Hash.ToLowerInvariant()

# LAN detection must either return a routable IPv4 or fail closed; never
# 127.0.0.1/169.254.x (phones could not open the table QR).
$oldEap = $ErrorActionPreference
$ErrorActionPreference = "Continue"
try {
    $detectOut = (& $PhpExe -c $PhpIni $InitScript --print-lan-ip 2>&1 | Out-String).Trim()
    $detectExit = $LASTEXITCODE
} finally {
    $ErrorActionPreference = $oldEap
}
$results["lanIpDetection"] = [ordered]@{ exit = $detectExit; output = $detectOut }
$detectOk = ($detectExit -eq 0 -and $detectOut -match '^\d{1,3}(\.\d{1,3}){3}$' -and $detectOut -notmatch '^(127\.|169\.254\.|0\.)') -or $detectExit -eq 2
Assert-True "lanIpDetection" $detectOk "exit=$detectExit output=$detectOut"

# The offline installer now requires at least one vendor public key. The key
# material is irrelevant here (no license is imported); 32 zero bytes only
# satisfy the fail-closed shape check.
$licenseKeysFile = Join-Path $OutDir "public-keys.json"
[IO.File]::WriteAllText($licenseKeysFile,
    '{"test-key-1":"AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA="}',
    (New-Object Text.UTF8Encoding($false)))
$results["licenseKeysFile"] = $licenseKeysFile

$pidsBefore = Get-MysqldIds

# --- failure run: tampered migration SHA -----------------------------------
$badMigrations = Join-Path $OutDir "migrations-bad"
Copy-Item -LiteralPath $MigrationSource -Destination $badMigrations -Recurse -Force
$badManifestPath = Join-Path $badMigrations "migrations.json"
$manifest = [IO.File]::ReadAllText($badManifestPath, [Text.Encoding]::UTF8) | ConvertFrom-Json
$originalSha = [string]$manifest.migrations[0].sha256
$tamperedSha = $(if ($originalSha.StartsWith("0")) { "1" } else { "0" }) + $originalSha.Substring(1)
$manifest.migrations[0].sha256 = $tamperedSha
[IO.File]::WriteAllText($badManifestPath, ($manifest | ConvertTo-Json -Depth 10), (New-Object Text.UTF8Encoding($false)))
$results["tamperedMigration"] = [string]$manifest.migrations[0].path
$results["originalSha256"] = $originalSha
$results["tamperedSha256"] = $tamperedSha

$failReport = Join-Path $OutDir "install-report-fail.json"
$retryReport = Join-Path $OutDir "install-report-retry.json"
# A stale success report must not survive a failed attempt.
[IO.File]::WriteAllText($failReport, "{`"success`": true, `"stale`": true}`n", (New-Object Text.UTF8Encoding($false)))

$fail = Invoke-Initializer "fail" $InstallRoot $DataRoot $SourceRoot $badMigrations $failReport
$results["failExitCode"] = $fail.ExitCode
Assert-True "exitCodeIs2" ($fail.ExitCode -eq 2) "actual=$($fail.ExitCode)"
Assert-True "stderrHasOff03Fail" ($fail.Stderr -match "OFF-03_FAIL") ("stderr=" + $fail.Stderr.Trim())
Assert-True "stderrNamesChecksumMismatch" ($fail.Stderr -match "migration checksum/size mismatch") ("stderr=" + $fail.Stderr.Trim())
Assert-True "stdoutHasNoSuccess" (-not ($fail.Stdout -match "OFF-03_INIT_PASS")) ("stdout=" + $fail.Stdout.Trim())
Assert-True "noReportFile" (-not (Test-Path -LiteralPath $failReport)) "report=$failReport"
# MySQL must really have run before the injected failure, otherwise the cleanup
# assertions below would be vacuous.
Assert-True "mysqlWasStarted" ($fail.Stdout -match "start temporary MySQL") ("stdout=" + $fail.Stdout.Trim())
Assert-True "mysqlDataInitialized" ((Test-Path -LiteralPath (Join-Path $DataRoot "mysql/data")) -and ((Get-ChildItem -LiteralPath (Join-Path $DataRoot "mysql/data") -Force -ErrorAction SilentlyContinue | Measure-Object).Count -gt 0)) "dir=$DataRoot/mysql/data"

$portClosedAfterFail = Wait-PortClosed $Port 10000
Assert-True "failPortReleased" $portClosedAfterFail "port=$Port"
$pidsAfterFail = Get-MysqldIds
$newPids = @($pidsAfterFail | Where-Object { $pidsBefore -notcontains $_ })
$results["newMysqldPidsAfterFail"] = $newPids
Assert-True "failNoNewMysqld" ($newPids.Count -eq 0) ("newPids=" + ($newPids -join ","))
$leftovers = Get-MysqldForDataRoot $DataRoot
$results["mysqldForDataRootAfterFail"] = @($leftovers | ForEach-Object { $_.ProcessId })
Assert-True "failNoMysqldForDataRoot" ($leftovers.Count -eq 0) ("count=" + $leftovers.Count)

# --- retry: pristine manifest, same data root ------------------------------
Remove-Item -LiteralPath $DataRoot -Recurse -Force -ErrorAction SilentlyContinue
if (Test-Path -LiteralPath $DataRoot) { throw "cannot remove failed data root: $DataRoot" }

$retry = Invoke-Initializer "retry" $InstallRoot $DataRoot $SourceRoot $MigrationSource $retryReport
$results["retryExitCode"] = $retry.ExitCode
Assert-True "retryExitCodeIs0" ($retry.ExitCode -eq 0) ("actual=$($retry.ExitCode); stderr=" + $retry.Stderr.Trim())
Assert-True "retryStdoutPass" ($retry.Stdout -match "OFF-03_INIT_PASS") ("stdout=" + $retry.Stdout.Trim())
Assert-True "retryReportExists" (Test-Path -LiteralPath $retryReport) "report=$retryReport"
if (Test-Path -LiteralPath $retryReport) {
    $report = [IO.File]::ReadAllText($retryReport, [Text.Encoding]::UTF8) | ConvertFrom-Json
    $results["retryReport"] = [ordered]@{
        success = $report.success
        shutdownMethod = $report.mysql.shutdown.method
        forcedKill = $report.mysql.shutdown.forcedKill
        portReleased = $report.mysql.shutdown.portReleased
        cleanupErrors = @($report.mysql.shutdown.errors).Count
        targetVerified = $report.uploadsJunction.targetVerified
        tablesCount = $report.mysql.verify.tablesCount
        lanIp = $report.lan.ip
        lanUrl = $report.lan.url
        lanSource = $report.lan.source
        h5OrderUrl = $report.mysql.verify.h5OrderUrl
        qrCurrent = $report.qr.currentKeyVersion
    }
    Assert-True "retryReportSuccess" ([bool]$report.success) "success=$($report.success)"
    Assert-True "retryReportGracefulShutdown" ($report.mysql.shutdown.method -eq "mysqladmin") "method=$($report.mysql.shutdown.method)"
    Assert-True "retryReportNoForcedKill" (-not [bool]$report.mysql.shutdown.forcedKill) "forcedKill=$($report.mysql.shutdown.forcedKill)"
    Assert-True "retryReportPortReleased" ([bool]$report.mysql.shutdown.portReleased) "portReleased=$($report.mysql.shutdown.portReleased)"
    Assert-True "retryReportNoCleanupErrors" (@($report.mysql.shutdown.errors).Count -eq 0) ("errors=" + (@($report.mysql.shutdown.errors) -join "; "))
    Assert-True "retryReportLanIp" ($report.lan.ip -eq "192.168.50.10") "ip=$($report.lan.ip)"
    Assert-True "retryReportLanUrl" ($report.lan.url -eq "http://192.168.50.10:8081/") "url=$($report.lan.url)"
    Assert-True "retryReportH5OrderUrl" ($report.mysql.verify.h5OrderUrl -eq "http://192.168.50.10:8081/") "h5=$($report.mysql.verify.h5OrderUrl)"
    Assert-True "retryReportQrKey" ($report.qr.currentKeyVersion -eq "qr-v1" -and [int]$report.qr.keyCount -ge 1) "qr=$($report.qr.currentKeyVersion)/$($report.qr.keyCount)"
    Assert-True "retryReportFourUrls" ($report.lan.urls.h5 -eq "http://192.168.50.10:8081/" -and
        $report.lan.urls.boss -eq "http://192.168.50.10:8081/boss/" -and
        $report.lan.urls.kds -eq "http://192.168.50.10:8081/kds/" -and
        $report.lan.urls.waiter -eq "http://192.168.50.10:8081/waiter/") "urls=$($report.lan.urls | ConvertTo-Json -Compress)"

    # offline.env is intentionally unreadable to Users, so verify it through the
    # installer report (ACL result) rather than reading the secret file.
    $envAcl = @($report.aclSecret | Where-Object { $_.path -eq "config/offline.env" })
    Assert-True "retryOfflineEnvAcl" ($envAcl.Count -eq 1 -and -not [bool]$envAcl[0].usersReadable) "acl=$($envAcl | ConvertTo-Json -Compress)"
    Assert-True "retryOfflineEnvPresent" (@($report.files) -contains "offline.env") "files=$(@($report.files) -join ',')"
    # The report proved Users cannot read it; grant this test process read only,
    # then inspect the generated fields (the test data root is disposable).
    & "$env:SystemRoot\System32\icacls.exe" (Join-Path $DataRoot "config/offline.env") /grant "*$($MeSid):R" /Q 2>$null | Out-Null
    $envText = Read-Text (Join-Path $DataRoot "config/offline.env")
    Assert-True "retryOfflineEnvQrKeyring" ($envText -match 'LICENSE_QR_KEYS_JSON="\{' -and $envText -match 'LICENSE_QR_CURRENT_KEY="qr-v1"') "offline.env missing QR keyring"
    Assert-True "retryOfflineEnvLanUrl" ($envText -match 'LAN_URL="http://192\.168\.50\.10:8081/"') "offline.env missing LAN_URL"
    $serverJson = [IO.File]::ReadAllText((Join-Path $DataRoot "config/server.json"), [Text.Encoding]::UTF8) | ConvertFrom-Json
    Assert-True "retryServerJsonLanUrl" ($serverJson.lanUrl -eq "http://192.168.50.10:8081/") "lanUrl=$($serverJson.lanUrl)"
    Assert-True "retryServerJsonLocalUrl" ($serverJson.url -eq "http://127.0.0.1:8081/") "url=$($serverJson.url)"
    Assert-True "retryReportHttpPort" ([int]$report.lan.httpPort -eq 8081) "port=$($report.lan.httpPort)"
}
$portClosedAfterRetry = Wait-PortClosed $Port 10000
Assert-True "retryPortReleased" $portClosedAfterRetry "port=$Port"
$pidsAfterRetry = Get-MysqldIds
$newPidsRetry = @($pidsAfterRetry | Where-Object { $pidsBefore -notcontains $_ })
$results["newMysqldPidsAfterRetry"] = $newPidsRetry
Assert-True "retryNoNewMysqld" ($newPidsRetry.Count -eq 0) ("newPids=" + ($newPidsRetry -join ","))
$leftoversRetry = Get-MysqldForDataRoot $DataRoot
$results["mysqldForDataRootAfterRetry"] = @($leftoversRetry | ForEach-Object { $_.ProcessId })
Assert-True "retryNoMysqldForDataRoot" ($leftoversRetry.Count -eq 0) ("count=" + $leftoversRetry.Count)

# --- force-kill run: mysqladmin cannot shut down ----------------------------
# Build a hardlinked copy of the runtime; the real staging stays untouched.
# findstr.exe is substituted for mysqladmin.exe and always exits non-zero, so
# the initializer must fall back to taskkill, wait for the port, and still
# finish the install.
$forceInstallRoot = Join-Path $OutDir "install-force"
$forceDataRoot = Join-Path $OutDir "data-force"
$stubSourceRoot = Join-Path $OutDir "source-stub"
$forceJunction = Join-Path $forceInstallRoot "server/backend/web/uploads"
$forceReport = Join-Path $OutDir "install-report-force-kill.json"
New-Item -ItemType Directory -Force -Path (Join-Path $forceInstallRoot "server/backend/web") | Out-Null
New-HardlinkTree (Join-Path $SourceRoot "server/php") (Join-Path $stubSourceRoot "server/php")
New-HardlinkTree (Join-Path $SourceRoot "server/mysql") (Join-Path $stubSourceRoot "server/mysql")
New-HardlinkTree (Join-Path $SourceRoot "server/backend/services/license") (Join-Path $stubSourceRoot "server/backend/services/license")
# AES-256-GCM capability is resolved from the installed crypto service before
# MySQL starts, so the stubbed runtime must include it as well.
New-HardlinkTree (Join-Path $SourceRoot "server/backend/services/crypto") (Join-Path $stubSourceRoot "server/backend/services/crypto")
$stubMysqladmin = Join-Path $stubSourceRoot "server/mysql/bin/mysqladmin.exe"
$realMysqladmin = Join-Path $stubSourceRoot "server/mysql/bin/mysqladmin-real.exe"
Move-Item -LiteralPath $stubMysqladmin -Destination $realMysqladmin
# The stub forwards ping (readiness probe) to the real client and fails only
# for shutdown, so the install reaches the cleanup fallback deterministically.
$stubCode = @'
using System;
using System.Diagnostics;
using System.IO;

class MysqladminStub
{
    static int Main(string[] args)
    {
        foreach (var arg in args)
        {
            if (string.Equals(arg, "shutdown", StringComparison.OrdinalIgnoreCase))
            {
                Console.Error.WriteLine("injected mysqladmin shutdown failure");
                return 1;
            }
        }
        var dir = Path.GetDirectoryName(typeof(MysqladminStub).Assembly.Location);
        var psi = new ProcessStartInfo(Path.Combine(dir, "mysqladmin-real.exe"));
        psi.UseShellExecute = false;
        psi.Arguments = string.Join(" ", args);
        using (var process = Process.Start(psi))
        {
            process.WaitForExit();
            return process.ExitCode;
        }
    }
}
'@
Add-Type -TypeDefinition $stubCode -OutputAssembly $stubMysqladmin -OutputType ConsoleApplication
if (-not (Test-Path -LiteralPath $stubMysqladmin)) { throw "cannot build mysqladmin stub: $stubMysqladmin" }

$force = Invoke-Initializer "force-kill" $forceInstallRoot $forceDataRoot $stubSourceRoot $MigrationSource $forceReport
$results["forceKillExitCode"] = $force.ExitCode
Assert-True "forceKillExitCodeIs0" ($force.ExitCode -eq 0) ("actual=$($force.ExitCode); stderr=" + $force.Stderr.Trim())
if (Test-Path -LiteralPath $forceReport) {
    $forceJson = [IO.File]::ReadAllText($forceReport, [Text.Encoding]::UTF8) | ConvertFrom-Json
    $results["forceKillReport"] = [ordered]@{
        success = $forceJson.success
        shutdownMethod = $forceJson.mysql.shutdown.method
        forcedKill = $forceJson.mysql.shutdown.forcedKill
        portReleased = $forceJson.mysql.shutdown.portReleased
        cleanupErrors = @($forceJson.mysql.shutdown.errors).Count
        warningCount = @($forceJson.mysql.shutdown.warnings).Count
        targetVerified = $forceJson.uploadsJunction.targetVerified
        tablesCount = $forceJson.mysql.verify.tablesCount
    }
    Assert-True "forceKillReportSuccess" ([bool]$forceJson.success) "success=$($forceJson.success)"
    Assert-True "forceKillShutdownFailed" ($forceJson.mysql.shutdown.method -eq "mysqladmin-failed") "method=$($forceJson.mysql.shutdown.method)"
    Assert-True "forceKillUsedFallback" ([bool]$forceJson.mysql.shutdown.forcedKill) "forcedKill=$($forceJson.mysql.shutdown.forcedKill)"
    Assert-True "forceKillPortReleasedInReport" ([bool]$forceJson.mysql.shutdown.portReleased) "portReleased=$($forceJson.mysql.shutdown.portReleased)"
    Assert-True "forceKillNoCleanupErrors" (@($forceJson.mysql.shutdown.errors).Count -eq 0) ("errors=" + (@($forceJson.mysql.shutdown.errors) -join "; "))
    Assert-True "forceKillHasWarning" (@($forceJson.mysql.shutdown.warnings).Count -gt 0) "warnings=0"
} else {
    Assert-True "forceKillReportExists" $false "report=$forceReport"
}
$portClosedAfterForce = Wait-PortClosed $Port 10000
Assert-True "forceKillPortClosed" $portClosedAfterForce "port=$Port"
$pidsAfterForce = Get-MysqldIds
$newPidsForce = @($pidsAfterForce | Where-Object { $pidsBefore -notcontains $_ })
$results["newMysqldPidsAfterForceKill"] = $newPidsForce
Assert-True "forceKillNoNewMysqld" ($newPidsForce.Count -eq 0) ("newPids=" + ($newPidsForce -join ","))
$leftoversForce = Get-MysqldForDataRoot $forceDataRoot
$results["mysqldForDataRootAfterForceKill"] = @($leftoversForce | ForEach-Object { $_.ProcessId })
Assert-True "forceKillNoMysqldForDataRoot" ($leftoversForce.Count -eq 0) ("count=" + $leftoversForce.Count)

Remove-Junction $forceJunction
Grant-TestDataRootAccess $forceDataRoot
Remove-Item -LiteralPath $forceDataRoot -Recurse -Force -ErrorAction SilentlyContinue
Remove-Item -LiteralPath $stubSourceRoot -Recurse -Force -ErrorAction SilentlyContinue
Remove-Item -LiteralPath $forceInstallRoot -Recurse -Force -ErrorAction SilentlyContinue
$results["forceKillDataRootRemoved"] = -not (Test-Path -LiteralPath $forceDataRoot)

# Best-effort cleanup of the restricted success data root; evidence logs and
# reports stay in $OutDir.
Remove-Junction $UploadsJunction
Grant-TestDataRootAccess $DataRoot
Remove-Item -LiteralPath $DataRoot -Recurse -Force -ErrorAction SilentlyContinue
$results["dataRootRemoved"] = -not (Test-Path -LiteralPath $DataRoot)

$results["generatedAt"] = (Get-Date).ToString("o")
$results["failures"] = @($failures)
[IO.File]::WriteAllText((Join-Path $OutDir "failure-injection.json"),
    ($results | ConvertTo-Json -Depth 8), (New-Object Text.UTF8Encoding($false)))

if ($failures.Count -gt 0) {
    $failures | Set-Content (Join-Path $OutDir "failures.txt") -Encoding utf8
    Write-Error ("INITIALIZER FAILURE-INJECTION FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-03_FAILURE_INJECTION_PASS $OutDir"
