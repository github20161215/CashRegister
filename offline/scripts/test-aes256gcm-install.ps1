<#
.SYNOPSIS
AES-256-GCM installation matrix for OFF-03.

Scenarios (all data roots are disposable trees under work/):
  1. sodium AES disabled, OpenSSL available  -> install succeeds, report=openssl
  2. default runtime (sodium AES available)   -> install succeeds, report=sodium
  3. both backends unavailable                -> exit 2, failure report, no config
  4. invalid LAN IP (non-crypto failure)      -> exit 2, failure report with phase

Also asserts that offline/installer/setup.iss captures PHP stdout/stderr, reads
the machine-readable failure report, and cannot show the Finished page after a
failed initializer. The installer itself is not executed: it would register
Windows services and modify C:\ProgramData, which this task forbids.
#>
param(
    [string]$OutDir = "",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$SourceRoot = "",
    [string]$InitScript = "",
    [int]$BasePort = 3341,
    [string]$ProductVersion = "2026.11.16.2"
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
# Normalize every externally supplied path to an absolute path. The initializer
# forwards the install/data roots to mysqld as --basedir/--datadir, and child
# processes resolve relative paths against the OS working directory rather than
# the caller's PowerShell location, so relative inputs must never leak through.
function Resolve-AbsolutePath([string]$Path) {
    if ([string]::IsNullOrWhiteSpace($Path)) { return $Path }
    if ([IO.Path]::IsPathRooted($Path)) { return [IO.Path]::GetFullPath($Path) }
    $base = $PWD.ProviderPath
    if ([string]::IsNullOrWhiteSpace($base)) { $base = [Environment]::CurrentDirectory }
    return [IO.Path]::GetFullPath((Join-Path $base $Path))
}

if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-release-2026.11.16.2/tests/install-matrix" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $RepoRoot "offline/staging/server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $RepoRoot "offline/staging/server/php/php.ini" }
if ($SourceRoot -eq "") { $SourceRoot = Join-Path $RepoRoot "offline/staging" }
if ($InitScript -eq "") { $InitScript = Join-Path $RepoRoot "offline/scripts/initialize-instance.php" }

$OutDir = Resolve-AbsolutePath $OutDir
$PhpExe = Resolve-AbsolutePath $PhpExe
$PhpIni = Resolve-AbsolutePath $PhpIni
$SourceRoot = Resolve-AbsolutePath $SourceRoot
$InitScript = Resolve-AbsolutePath $InitScript

$failures = New-Object System.Collections.Generic.List[string]
$results = New-Object System.Collections.Generic.List[object]

function Assert-True([string]$Name, [bool]$Condition, [string]$Detail = "") {
    $results.Add([pscustomobject]@{ name = $Name; pass = $Condition; detail = $Detail })
    if (-not $Condition) { $script:failures.Add("$Name $Detail") }
}

function Read-Json([string]$Path) {
    return [IO.File]::ReadAllText($Path, [Text.Encoding]::UTF8) | ConvertFrom-Json
}

function Read-Text([string]$Path) {
    if (-not (Test-Path -LiteralPath $Path)) { return "" }
    return [IO.File]::ReadAllText($Path, [Text.Encoding]::UTF8)
}

function Invoke-Process([string]$Exe, [string]$ArgumentLine) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $Exe
    $psi.Arguments = $ArgumentLine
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
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out; Stderr = $err }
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

function Wait-PortClosed([int]$Port, [int]$TimeoutMs = 20000) {
    $deadline = [DateTime]::UtcNow.AddMilliseconds($TimeoutMs)
    while ([DateTime]::UtcNow -lt $deadline) {
        if (-not (Test-PortListening $Port)) { return $true }
        Start-Sleep -Milliseconds 200
    }
    return -not (Test-PortListening $Port)
}

function Grant-TestDataRootAccess([string]$DataRoot) {
    if (-not (Test-Path -LiteralPath $DataRoot)) { return }
    $me = ([Security.Principal.WindowsIdentity]::GetCurrent()).User.Value
    $licensePath = Join-Path $DataRoot "license"
    # Early crypto-availability failures happen before the initializer creates
    # the license directory; only target it when it exists.
    if (Test-Path -LiteralPath $licensePath) {
        & "$env:SystemRoot\System32\icacls.exe" $licensePath /grant "*$($me):(OI)(CI)F" /C /Q 2>$null | Out-Null
    }
    & "$env:SystemRoot\System32\icacls.exe" $DataRoot /grant "*$($me):(OI)(CI)F" /T /C /Q 2>$null | Out-Null
    foreach ($relative in @(
        "config\offline.env", "config\mysql-root.txt", "config\server.json",
        "config\installation.json", "config\admin-initial-password.txt",
        "license\clock.key", "license\clock.state"
    )) {
        $path = Join-Path $DataRoot $relative
        if (Test-Path -LiteralPath $path) {
            & "$env:SystemRoot\System32\icacls.exe" $path /grant "*$($me):F" /Q 2>$null | Out-Null
        }
    }
}

function Remove-Junction([string]$Path) {
    if (Test-Path -LiteralPath $Path) {
        & cmd.exe /c rmdir "`"$Path`"" | Out-Null
    }
}

function Remove-ScenarioTree([string]$ScenarioDir) {
    if (-not (Test-Path -LiteralPath $ScenarioDir)) { return }
    Remove-Junction (Join-Path $ScenarioDir "install/server/backend/web/uploads")
    Grant-TestDataRootAccess (Join-Path $ScenarioDir "data")
    Remove-Item -LiteralPath $ScenarioDir -Recurse -Force -ErrorAction SilentlyContinue
}

function Copy-Evidence([string]$ScenarioDir, [string]$Name, [string]$ReportPath) {
    $evidence = Join-Path $OutDir "evidence/$Name"
    New-Item -ItemType Directory -Force -Path $evidence | Out-Null
    foreach ($relative in @(
        "diagnostics/initialize-failure.json",
        "diagnostics/initialize-instance.stdout.log", "diagnostics/initialize-instance.stderr.log",
        "config/server.json", "config/installation.json"
    )) {
        $source = Join-Path $ScenarioDir "data/$relative"
        if (Test-Path -LiteralPath $source) {
            Copy-Item -LiteralPath $source (Join-Path $evidence ([IO.Path]::GetFileName($relative))) -Force
        }
    }
    if (Test-Path -LiteralPath $ReportPath) {
        Copy-Item -LiteralPath $ReportPath (Join-Path $evidence "install-report.json") -Force
    }
}

function Invoke-Initializer(
    [string]$Name,
    [string]$ExtraPhpArgs,
    [int]$Port,
    [string]$LanIp = "192.0.2.10",
    [scriptblock]$PrepareData = $null,
    [string]$SourceRootOverride = ""
) {
    $scenarioDir = Join-Path $OutDir $Name
    Remove-ScenarioTree $scenarioDir
    $installRoot = Join-Path $scenarioDir "install"
    $dataRoot = Join-Path $scenarioDir "data"
    $effectiveSourceRoot = if ($SourceRootOverride -ne "") { Resolve-AbsolutePath $SourceRootOverride } else { $SourceRoot }
    New-Item -ItemType Directory -Force -Path (Join-Path $installRoot "server/backend/web") | Out-Null
    if ($null -ne $PrepareData) {
        New-Item -ItemType Directory -Force -Path $dataRoot | Out-Null
        & $PrepareData $dataRoot
    }
    # This harness is not elevated. The initializer's final ACL stage gives
    # Administrators/SYSTEM full control and Users read-only on diagnostics, so a
    # non-elevated process cannot create the success report inside the data root
    # afterwards. The real installer runs elevated and uses the default path;
    # here we point --report at a writable scenario directory and keep the
    # production default untouched.
    $reportPath = Join-Path $scenarioDir "install-report.json"
    foreach ($pathToCheck in @($PhpExe, $PhpIni, $InitScript, $installRoot, $dataRoot, $effectiveSourceRoot, $reportPath)) {
        if (-not [IO.Path]::IsPathRooted($pathToCheck)) {
            throw "initializer inputs must be absolute paths: $pathToCheck"
        }
    }

    $argLine = "-c `"$PhpIni`" "
    if ($ExtraPhpArgs -ne "") { $argLine += "$ExtraPhpArgs " }
    $argLine += "`"$InitScript`" " +
        "--install-root=`"$installRoot`" --data-root=`"$dataRoot`" " +
        "--source-root=`"$effectiveSourceRoot`" --mysql-port=$Port --lan-ip=$LanIp " +
        "--admin-phone=13800138000 --admin-password=TestPass1234 " +
        "--product-version=$ProductVersion --report=`"$reportPath`""

    $proc = Invoke-Process $PhpExe $argLine
    $logDir = Join-Path $scenarioDir "logs"
    New-Item -ItemType Directory -Force -Path $logDir | Out-Null
    [IO.File]::WriteAllText((Join-Path $logDir "initialize-instance.stdout.log"), $proc.Stdout, (New-Object System.Text.UTF8Encoding($false)))
    [IO.File]::WriteAllText((Join-Path $logDir "initialize-instance.stderr.log"), $proc.Stderr, (New-Object System.Text.UTF8Encoding($false)))
    # The initializer locks the license subtree and restricts config secrets to
    # SYSTEM/Administrators. This throwaway tree is owned by the test account, so
    # restore access before reading evidence. The ACL results were already
    # captured inside install-report.json.
    Grant-TestDataRootAccess $dataRoot
    Copy-Evidence $scenarioDir $Name $reportPath

    return [pscustomobject]@{
        Name = $Name
        Dir = $scenarioDir
        ExitCode = $proc.ExitCode
        Stdout = $proc.Stdout
        Stderr = $proc.Stderr
        ReportPath = $reportPath
        FailurePath = Join-Path $dataRoot "diagnostics/initialize-failure.json"
        ConfigDir = Join-Path $dataRoot "config"
        DataRoot = $dataRoot
    }
}

foreach ($existing in @("openssl-only", "sodium-default", "crypto-unavailable", "preflight-failure", "preflight-data-dir", "preflight-unprobed")) {
    Remove-ScenarioTree (Join-Path $OutDir $existing)
}
Remove-Item -LiteralPath $OutDir -Recurse -Force -ErrorAction SilentlyContinue
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
$emptySourceRoot = Join-Path $OutDir "empty-source"
New-Item -ItemType Directory -Force -Path $emptySourceRoot | Out-Null

$phpVersion = (& $PhpExe -v 2>&1 | Select-Object -First 1)
Assert-True "staged-php-exists" (Test-Path -LiteralPath $PhpExe) $PhpExe
Assert-True "staged-crypto-service" (Test-Path -LiteralPath (Join-Path $SourceRoot "server/backend/services/crypto/Aes256Gcm.php")) "Aes256Gcm.php must be staged"

# 1. Old CPU: sodium AES disabled, OpenSSL available.
$aesFunctions = "sodium_crypto_aead_aes256gcm_is_available,sodium_crypto_aead_aes256gcm_encrypt,sodium_crypto_aead_aes256gcm_decrypt"
$opensslOnly = Invoke-Initializer "openssl-only" "-d disable_functions=$aesFunctions" $BasePort
Assert-True "openssl-only-exit-0" ($opensslOnly.ExitCode -eq 0) "exit=$($opensslOnly.ExitCode) stderr=$($opensslOnly.Stderr)"
Assert-True "openssl-only-port-closed" (Wait-PortClosed $BasePort) "port=$BasePort"
$report = $null
if (Test-Path -LiteralPath $opensslOnly.ReportPath) { $report = Read-Json $opensslOnly.ReportPath }
Assert-True "openssl-only-report-exists" ($null -ne $report) $opensslOnly.ReportPath
Assert-True "openssl-only-success" ($null -ne $report -and [bool]$report.success) "success=$($report.success)"
Assert-True "openssl-only-backend" ($null -ne $report -and [string]$report.aes256gcmBackend -eq "openssl") "backend=$($report.aes256gcmBackend)"
foreach ($file in @("offline.env", "server.json", "installation.json")) {
    Assert-True "openssl-only-$file" (Test-Path -LiteralPath (Join-Path $opensslOnly.ConfigDir $file)) (Join-Path $opensslOnly.ConfigDir $file)
}
$installation = $null
if (Test-Path -LiteralPath (Join-Path $opensslOnly.ConfigDir "installation.json")) {
    $installation = Read-Json (Join-Path $opensslOnly.ConfigDir "installation.json")
}
Assert-True "openssl-only-product-version" ($null -ne $installation -and [string]$installation.productVersion -eq $ProductVersion) "version=$($installation.productVersion)"
$offlineEnv = Read-Text (Join-Path $opensslOnly.ConfigDir "offline.env")
Assert-True "openssl-only-qr-keyring" ($offlineEnv -match 'LICENSE_QR_KEYS_JSON="\{') "offline.env missing QR keyring"

# 2. Default runtime: sodium is still the preferred backend.
$sodiumRun = Invoke-Initializer "sodium-default" "" ($BasePort + 1)
Assert-True "sodium-default-exit-0" ($sodiumRun.ExitCode -eq 0) "exit=$($sodiumRun.ExitCode) stderr=$($sodiumRun.Stderr)"
Assert-True "sodium-default-port-closed" (Wait-PortClosed ($BasePort + 1)) "port=$($BasePort + 1)"
$sodiumReport = $null
if (Test-Path -LiteralPath $sodiumRun.ReportPath) { $sodiumReport = Read-Json $sodiumRun.ReportPath }
Assert-True "sodium-default-success" ($null -ne $sodiumReport -and [bool]$sodiumReport.success) "success=$($sodiumReport.success)"
Assert-True "sodium-default-backend" ($null -ne $sodiumReport -and [string]$sodiumReport.aes256gcmBackend -eq "sodium") "backend=$($sodiumReport.aes256gcmBackend)"
foreach ($file in @("offline.env", "server.json", "installation.json")) {
    Assert-True "sodium-default-$file" (Test-Path -LiteralPath (Join-Path $sodiumRun.ConfigDir $file)) (Join-Path $sodiumRun.ConfigDir $file)
}

# 3. Neither backend: fail closed with a machine-readable report.
$noCryptoArgs = "-d disable_functions=$aesFunctions,openssl_encrypt,openssl_decrypt,openssl_get_cipher_methods"
$unavailable = Invoke-Initializer "crypto-unavailable" $noCryptoArgs ($BasePort + 2)
Assert-True "crypto-unavailable-exit-2" ($unavailable.ExitCode -eq 2) "exit=$($unavailable.ExitCode)"
Assert-True "crypto-unavailable-off03-fail" ($unavailable.Stderr -match 'OFF-03_FAIL') "stderr=$($unavailable.Stderr)"
Assert-True "crypto-unavailable-report-exists" (Test-Path -LiteralPath $unavailable.FailurePath) $unavailable.FailurePath
$failure = $null
if (Test-Path -LiteralPath $unavailable.FailurePath) { $failure = Read-Json $unavailable.FailurePath }
Assert-True "crypto-unavailable-success-false" ($null -ne $failure -and -not [bool]$failure.success) "success=$($failure.success)"
Assert-True "crypto-unavailable-phase" ($null -ne $failure -and [string]$failure.phase -eq "crypto-availability") "phase=$($failure.phase)"
Assert-True "crypto-unavailable-backend" ($null -ne $failure -and [string]$failure.aes256gcmBackend -eq "unavailable") "backend=$($failure.aes256gcmBackend)"
Assert-True "crypto-unavailable-probe" ($null -ne $failure -and [string]$failure.cryptoProbeStatus -eq "probed") "probe=$($failure.cryptoProbeStatus)"
Assert-True "crypto-unavailable-sodium" ($null -ne $failure -and -not [bool]$failure.sodiumAvailable) "sodiumAvailable=$($failure.sodiumAvailable)"
Assert-True "crypto-unavailable-openssl" ($null -ne $failure -and -not [bool]$failure.opensslAvailable) "opensslAvailable=$($failure.opensslAvailable)"
Assert-True "crypto-unavailable-error" ($null -ne $failure -and -not [string]::IsNullOrWhiteSpace([string]$failure.error)) "error=$($failure.error)"
Assert-True "crypto-unavailable-no-install-report" (-not (Test-Path -LiteralPath $unavailable.ReportPath)) $unavailable.ReportPath
foreach ($file in @("offline.env", "server.json", "installation.json")) {
    Assert-True "crypto-unavailable-no-$file" (-not (Test-Path -LiteralPath (Join-Path $unavailable.ConfigDir $file))) (Join-Path $unavailable.ConfigDir $file)
}
Assert-True "crypto-unavailable-no-mysqld" (-not (Test-PortListening ($BasePort + 2))) "port=$($BasePort + 2)"

# 4. Non-crypto failure still writes the failure report (preflight phase).
$preflight = Invoke-Initializer "preflight-failure" "" ($BasePort + 3) "127.0.0.1"
Assert-True "preflight-exit-2" ($preflight.ExitCode -eq 2) "exit=$($preflight.ExitCode)"
$preflightFailure = $null
if (Test-Path -LiteralPath $preflight.FailurePath) { $preflightFailure = Read-Json $preflight.FailurePath }
Assert-True "preflight-report-exists" ($null -ne $preflightFailure) $preflight.FailurePath
Assert-True "preflight-phase" ($null -ne $preflightFailure -and [string]$preflightFailure.phase -eq "preflight") "phase=$($preflightFailure.phase)"
Assert-True "preflight-error-mentions-lan" ($null -ne $preflightFailure -and ([string]$preflightFailure.error -match 'LAN IP')) "error=$($preflightFailure.error)"
Assert-True "preflight-no-install-report" (-not (Test-Path -LiteralPath $preflight.ReportPath)) $preflight.ReportPath

# 5. Early data-directory preflight failure must report the real crypto
# environment. The adapter probe now runs before the data-directory check.
$preflightData = Invoke-Initializer "preflight-data-dir" "-d disable_functions=$aesFunctions" ($BasePort + 4) -PrepareData {
    param($dataRootForRun)
    $mysqlData = Join-Path $dataRootForRun "mysql/data"
    New-Item -ItemType Directory -Force -Path $mysqlData | Out-Null
    foreach ($name in @("one", "two", "three")) {
        Set-Content -LiteralPath (Join-Path $mysqlData "$name.txt") -Value $name
    }
}
Assert-True "preflight-data-dir-exit-2" ($preflightData.ExitCode -eq 2) "exit=$($preflightData.ExitCode) stderr=$($preflightData.Stderr)"
$preflightDataFailure = $null
if (Test-Path -LiteralPath $preflightData.FailurePath) { $preflightDataFailure = Read-Json $preflightData.FailurePath }
Assert-True "preflight-data-dir-report-exists" ($null -ne $preflightDataFailure) $preflightData.FailurePath
Assert-True "preflight-data-dir-phase" ($null -ne $preflightDataFailure -and [string]$preflightDataFailure.phase -eq "preflight") "phase=$($preflightDataFailure.phase)"
Assert-True "preflight-data-dir-probe" ($null -ne $preflightDataFailure -and [string]$preflightDataFailure.cryptoProbeStatus -eq "probed") "probe=$($preflightDataFailure.cryptoProbeStatus)"
Assert-True "preflight-data-dir-backend" ($null -ne $preflightDataFailure -and [string]$preflightDataFailure.aes256gcmBackend -eq "openssl") "backend=$($preflightDataFailure.aes256gcmBackend)"
Assert-True "preflight-data-dir-sodium" ($null -ne $preflightDataFailure -and $preflightDataFailure.sodiumAvailable -eq $false) "sodiumAvailable=$($preflightDataFailure.sodiumAvailable)"
Assert-True "preflight-data-dir-openssl" ($null -ne $preflightDataFailure -and $preflightDataFailure.opensslAvailable -eq $true) "opensslAvailable=$($preflightDataFailure.opensslAvailable)"
Assert-True "preflight-data-dir-error" ($null -ne $preflightDataFailure -and ([string]$preflightDataFailure.error -match 'data directory already initialized')) "error=$($preflightDataFailure.error)"
Assert-True "preflight-data-dir-no-secret" (-not ((Read-Text $preflightData.FailurePath) -match 'TestPass1234')) "failure report leaked the admin password"
Assert-True "preflight-data-dir-no-install-report" (-not (Test-Path -LiteralPath $preflightData.ReportPath)) $preflightData.ReportPath

# 6. When the crypto service was never loadable, the report must say
# not-probed and use null crypto fields (never false).
$unprobed = Invoke-Initializer "preflight-unprobed" "" ($BasePort + 5) "192.0.2.10" -SourceRootOverride $emptySourceRoot -PrepareData {
    param($dataRootForRun)
    $mysqlData = Join-Path $dataRootForRun "mysql/data"
    New-Item -ItemType Directory -Force -Path $mysqlData | Out-Null
    foreach ($name in @("one", "two", "three")) {
        Set-Content -LiteralPath (Join-Path $mysqlData "$name.txt") -Value $name
    }
}
Assert-True "preflight-unprobed-exit-2" ($unprobed.ExitCode -eq 2) "exit=$($unprobed.ExitCode) stderr=$($unprobed.Stderr)"
$unprobedFailure = $null
if (Test-Path -LiteralPath $unprobed.FailurePath) { $unprobedFailure = Read-Json $unprobed.FailurePath }
Assert-True "preflight-unprobed-report-exists" ($null -ne $unprobedFailure) $unprobed.FailurePath
Assert-True "preflight-unprobed-phase" ($null -ne $unprobedFailure -and [string]$unprobedFailure.phase -eq "preflight") "phase=$($unprobedFailure.phase)"
Assert-True "preflight-unprobed-probe" ($null -ne $unprobedFailure -and [string]$unprobedFailure.cryptoProbeStatus -eq "not-probed") "probe=$($unprobedFailure.cryptoProbeStatus)"
Assert-True "preflight-unprobed-backend-null" ($null -ne $unprobedFailure -and $null -eq $unprobedFailure.aes256gcmBackend) "backend=$($unprobedFailure.aes256gcmBackend)"
Assert-True "preflight-unprobed-sodium-null" ($null -ne $unprobedFailure -and $null -eq $unprobedFailure.sodiumAvailable) "sodiumAvailable=$($unprobedFailure.sodiumAvailable)"
Assert-True "preflight-unprobed-openssl-null" ($null -ne $unprobedFailure -and $null -eq $unprobedFailure.opensslAvailable) "opensslAvailable=$($unprobedFailure.opensslAvailable)"
Assert-True "preflight-unprobed-error" ($null -ne $unprobedFailure -and ([string]$unprobedFailure.error -match 'data directory already initialized')) "error=$($unprobedFailure.error)"

# 7. Installer source: capture logs, surface the report, never finish on failure.
$setupIss = Join-Path $RepoRoot "offline/installer/setup.iss"
$setupText = Read-Text $setupIss
$setupVersionPattern = '#define AppVersion "' + [regex]::Escape($ProductVersion) + '"'
Assert-True "setup-version" ($setupText -match $setupVersionPattern) "AppVersion mismatch"
Assert-True "setup-stdout-log" ($setupText -match 'initialize-instance\.stdout\.log') "stdout log missing"
Assert-True "setup-stderr-log" ($setupText -match 'initialize-instance\.stderr\.log') "stderr log missing"
Assert-True "setup-failure-report" ($setupText -match 'initialize-failure\.json') "failure report missing"
Assert-True "setup-reads-report" ($setupText -match 'ReadFailureMessage') "report parser missing"
Assert-True "setup-aborts-on-failure" ($setupText -match '(?s)if not RunInitializer.*?Abort;') "no Abort after failed initializer"
Assert-True "setup-skips-finished-page" ($setupText -match 'PageID = wpFinished') "Finished page not guarded"
Assert-True "setup-exit-code" ($setupText -match 'GetCustomSetupExitCode') "custom exit code missing"
Assert-True "setup-runs-services-after-report" (
    $setupText.IndexOf('VerifyInstallReport;') -lt $setupText.LastIndexOf('-OfflineRoot')
) "service registration must follow report verification"

# 8. Clean disposable trees; keep only non-secret evidence.
foreach ($scenario in @($opensslOnly, $sodiumRun, $unavailable, $preflight, $preflightData, $unprobed)) {
    Remove-ScenarioTree $scenario.Dir
}
Remove-Item -LiteralPath $emptySourceRoot -Recurse -Force -ErrorAction SilentlyContinue

$opensslBackend = if ($null -ne $report) { [string]$report.aes256gcmBackend } else { "" }
$sodiumBackend = if ($null -ne $sodiumReport) { [string]$sodiumReport.aes256gcmBackend } else { "" }
$unavailablePhase = if ($null -ne $failure) { [string]$failure.phase } else { "" }
$preflightPhase = if ($null -ne $preflightFailure) { [string]$preflightFailure.phase } else { "" }
$preflightDataPhase = if ($null -ne $preflightDataFailure) { [string]$preflightDataFailure.phase } else { "" }
$preflightDataBackend = if ($null -ne $preflightDataFailure) { [string]$preflightDataFailure.aes256gcmBackend } else { "" }
$unprobedPhase = if ($null -ne $unprobedFailure) { [string]$unprobedFailure.phase } else { "" }
$unprobedProbe = if ($null -ne $unprobedFailure) { [string]$unprobedFailure.cryptoProbeStatus } else { "" }
$summary = [ordered]@{
    generatedAt = (Get-Date).ToString("o")
    php = $phpVersion
    mode = "install-matrix"
    scenarios = @(
        [ordered]@{ name = "openssl-only"; exitCode = $opensslOnly.ExitCode; backend = $opensslBackend }
        [ordered]@{ name = "sodium-default"; exitCode = $sodiumRun.ExitCode; backend = $sodiumBackend }
        [ordered]@{ name = "crypto-unavailable"; exitCode = $unavailable.ExitCode; phase = $unavailablePhase }
        [ordered]@{ name = "preflight-failure"; exitCode = $preflight.ExitCode; phase = $preflightPhase }
        [ordered]@{ name = "preflight-data-dir"; exitCode = $preflightData.ExitCode; phase = $preflightDataPhase; backend = $preflightDataBackend }
        [ordered]@{ name = "preflight-unprobed"; exitCode = $unprobed.ExitCode; phase = $unprobedPhase; probe = $unprobedProbe }
    )
    pass = ($results | Where-Object { $_.pass }).Count
    fail = $failures.Count
    results = $results
}
[IO.File]::WriteAllText(
    (Join-Path $OutDir "summary.json"),
    (($summary | ConvertTo-Json -Depth 8) + "`n"),
    (New-Object System.Text.UTF8Encoding($false))
)

Write-Host ""
foreach ($result in $results) {
    if ($result.pass) {
        Write-Host "PASS $($result.name)"
    } else {
        Write-Host "FAIL $($result.name) $($result.detail)"
    }
}
Write-Host ""
Write-Host "===== AES256GCM INSTALL PASS=$($summary.pass) FAIL=$($summary.fail) ====="
if ($failures.Count -gt 0) { exit 1 }
exit 0
