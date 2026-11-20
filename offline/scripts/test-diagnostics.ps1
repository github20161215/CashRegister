<#
.SYNOPSIS
OFF-06 diagnostics bundle self-test.

Builds a ProgramData-like tree with sentinel secrets in config, logs and a
synthetic backup container, then verifies that diagnose-instance.php:
  * writes summary/license/backups/scan/manifest/SHA256SUMS;
  * never includes offline.env, mysql-root.txt, admin-initial-password.txt,
    clock.key or backup.key;
  * redacts password/token/Bearer values from log tails;
  * fails closed when a forbidden file is injected, leaving no bundle;
  * removes .diag-* / *.zip.tmp-* staging after kill, and rejects concurrent
    backup/restore via maintenance.lock.
#>
param(
    [string]$OutDir = "",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$Stage = ""
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-06-2026-11-01/diagnostics" }
if ($Stage -eq "") { $Stage = Join-Path $RepoRoot "offline/staging" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $Stage "server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $Stage "server/php/php.ini" }
$DiagScript = Join-Path $RepoRoot "offline/scripts/diagnose-instance.php"
$LockHelper = Join-Path $RepoRoot "tools/hold-maintenance-lock.php"

$Root = Join-Path $OutDir "programdata"
$ConfigDir = Join-Path $Root "config"
$DataDir = Join-Path $Root "data"
$LogsDir = Join-Path $DataDir "logs"
$LicenseDir = Join-Path $Root "license"
$BackupsDir = Join-Path $Root "backups"
$DiagDir = Join-Path $Root "diagnostics"
$Bundle = Join-Path $DiagDir "diagnostics.zip"

$failures = New-Object System.Collections.Generic.List[string]
$results = New-Object System.Collections.Generic.List[object]

function Assert-True([string]$Name, [bool]$Condition, [string]$Detail = "") {
    $results.Add([pscustomobject]@{ name = $Name; pass = $Condition; detail = $Detail })
    if (-not $Condition) { $script:failures.Add("$Name $Detail") }
}
function Write-Utf8([string]$Path, [string]$Text) {
    $parent = Split-Path -Parent $Path
    if ($parent -and -not (Test-Path -LiteralPath $parent)) { New-Item -ItemType Directory -Force -Path $parent | Out-Null }
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}
function Read-Json([string]$Path) {
    return [IO.File]::ReadAllText($Path, [Text.Encoding]::UTF8) | ConvertFrom-Json
}
function Invoke-PhpScript([string]$ScriptPath, [string[]]$Arguments) {
    $line = "-c `"$PhpIni`" `"$ScriptPath`" " + ($Arguments -join " ")
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $PhpExe; $psi.Arguments = $line; $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true; $psi.RedirectStandardError = $true; $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process; $proc.StartInfo = $psi; $proc.Start() | Out-Null
    $out = $proc.StandardOutput.ReadToEnd(); $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit(); $code = [int]$proc.ExitCode; $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out; Stderr = $err; Text = ($out + $err) }
}
function Remove-TestTree([string]$Path) {
    if (Test-Path -LiteralPath $Path) {
        Remove-Item -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue
    }
}
function Get-ZipText([string]$ZipPath, [string]$EntryName) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem | Out-Null
    $zip = [System.IO.Compression.ZipFile]::OpenRead($ZipPath)
    try {
        $entry = $zip.GetEntry($EntryName)
        if ($null -eq $entry) { return $null }
        $reader = New-Object IO.StreamReader($entry.Open(), [Text.Encoding]::UTF8)
        try { return $reader.ReadToEnd() } finally { $reader.Dispose() }
    } finally { $zip.Dispose() }
}
function Get-ZipNames([string]$ZipPath) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem | Out-Null
    $zip = [System.IO.Compression.ZipFile]::OpenRead($ZipPath)
    try { return @($zip.Entries | ForEach-Object { $_.FullName }) } finally { $zip.Dispose() }
}
function Hash-ZipEntry([string]$ZipPath, [string]$EntryName) {
    Add-Type -AssemblyName System.IO.Compression.FileSystem | Out-Null
    $zip = [System.IO.Compression.ZipFile]::OpenRead($ZipPath)
    try {
        $entry = $zip.GetEntry($EntryName)
        if ($null -eq $entry) { return "" }
        $stream = $entry.Open()
        try {
            $sha = [System.Security.Cryptography.SHA256]::Create()
            try { return -join ($sha.ComputeHash($stream) | ForEach-Object { $_.ToString("x2") }) }
            finally { $sha.Dispose() }
        } finally { $stream.Dispose() }
    } finally { $zip.Dispose() }
}
function New-FakeContainer([string]$Path, [string]$Mode) {
    $header = [ordered]@{
        format = "lsf-offline-backup"; version = 1
        metadata = [ordered]@{ createdAt = "2026-11-01T00:00:00+00:00"; mode = $Mode; shopCode = "SH-DIAG" }
        recipients = @([ordered]@{ type = "argon2id"; keyId = "diag-recovery" })
        payload = [ordered]@{ sha256 = ("a" * 64); chunkCount = 1 }
    } | ConvertTo-Json -Depth 8 -Compress
    $headerBytes = [Text.Encoding]::UTF8.GetBytes($header)
    $lenBytes = [BitConverter]::GetBytes([int]$headerBytes.Length)
    [Array]::Reverse($lenBytes)
    $magic = [Text.Encoding]::ASCII.GetBytes("LSFBAK1`n")
    $body = [Text.Encoding]::ASCII.GetBytes("FAKE-CIPHERTEXT")
    $all = New-Object byte[] ($magic.Length + 4 + $headerBytes.Length + $body.Length)
    [Array]::Copy($magic, 0, $all, 0, $magic.Length)
    [Array]::Copy($lenBytes, 0, $all, $magic.Length, 4)
    [Array]::Copy($headerBytes, 0, $all, $magic.Length + 4, $headerBytes.Length)
    [Array]::Copy($body, 0, $all, $magic.Length + 4 + $headerBytes.Length, $body.Length)
    [IO.File]::WriteAllBytes($Path, $all)
}

foreach ($required in @($PhpExe, $PhpIni, $DiagScript, $LockHelper)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
Remove-TestTree $OutDir
New-Item -ItemType Directory -Force -Path $ConfigDir, $LogsDir, (Join-Path $LogsDir "nested"), $LicenseDir, $BackupsDir, (Join-Path $BackupsDir "daily"), $DiagDir | Out-Null

$installationId = "LSF-DIAG-" + ([guid]::NewGuid().ToString("N").Substring(0, 8).ToUpperInvariant())
Write-Utf8 (Join-Path $ConfigDir "installation.json") (([ordered]@{
    schemaVersion = 1; installationId = $installationId; shopCode = "SH-DIAG"; productVersion = "2026.10.31.1"
    lanIp = "192.168.50.20"; lanUrl = "http://192.168.50.20:8081/"; httpPort = 8081
} | ConvertTo-Json -Compress) + "`n")
Write-Utf8 (Join-Path $ConfigDir "server.json") ('{"url":"http://127.0.0.1:8081/","lanUrl":"http://192.168.50.20:8081/"}' + "`n")
Write-Utf8 (Join-Path $ConfigDir "offline.env") @"
DEPLOYMENT_MODE=offline
LICENSE_ENFORCEMENT=1
DB_DSN="mysql:host=127.0.0.1;port=1;dbname=diag_missing;charset=utf8mb4"
DB_USER="diag"
DB_PASS="DIAG-DB-PASS-SENTINEL"
CLOCK_KEY_FILE="C:\ProgramData\Lishoufu\license\clock.key"
CLOCK_STATE_FILE="C:\ProgramData\Lishoufu\license\clock.state"
"@
Write-Utf8 (Join-Path $ConfigDir "mysql-root.txt") "DIAG-ROOT-SECRET`n"
Write-Utf8 (Join-Path $ConfigDir "admin-initial-password.txt") "DIAG-ADMIN-SECRET`n"
Write-Utf8 (Join-Path $ConfigDir "recovery-recipient.json") ('{"payload":{"documentType":"recovery-recipient"}}' + "`n")
Write-Utf8 (Join-Path $LicenseDir "clock.state") ('{"schemaVersion":1,"installationId":"' + $installationId + '","maxSeenUtc":"2026-05-01T00:00:00Z","sequence":1,"keyId":"diag-key"}' + "`n")
Write-Utf8 (Join-Path $LicenseDir "clock.key") "DIAG-CLOCK-KEY-SENTINEL`n"
Write-Utf8 (Join-Path $BackupsDir "backup.key") ('{"version":1,"keyId":"local","cipher":"dpapi-localmachine","protected":"DIAG-BACKUP-KEY-SENTINEL"}' + "`n")
Write-Utf8 (Join-Path $LogsDir "app.log") @"
2026-11-01 03:30:00 normal startup
2026-11-01 03:30:01 password=SuperSecretValue
2026-11-01 03:30:02 DB_PASS=DIAG-DB-PASS-SENTINEL
2026-11-01 03:30:03 Authorization: Bearer abcdefghijklmnop
2026-11-01 03:30:04 {"token":"json-secret-value"}
2026-11-01 03:30:05 password=[REDACTED] already redacted
"@
Write-Utf8 (Join-Path $LogsDir "nested/worker.log") "worker batch ok`n"
$utf16Log = "2026-11-01 03:31:00 `"token`":`"utf16-secret-value`"`r`n"
[IO.File]::WriteAllBytes((Join-Path $LogsDir "utf16.log"), [Text.Encoding]::Unicode.GetBytes($utf16Log))
New-FakeContainer (Join-Path $BackupsDir "portable.lsfbak") "portable"
New-FakeContainer (Join-Path $BackupsDir "daily/Lishoufu-backup-20261101-033000.lsfbak") "local-only"
Write-Utf8 (Join-Path $BackupsDir "manual/keep.lsfbak") "not-a-container"

$bundle1 = Join-Path $DiagDir "diag1.zip"
$run1 = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$bundle1`"", "--json")
Write-Utf8 (Join-Path $OutDir "diag1.out.txt") $run1.Text
Assert-True "diag-exit" ($run1.ExitCode -eq 0) "exit=$($run1.ExitCode) out=$($run1.Text)"
Assert-True "diag-bundle" (Test-Path -LiteralPath $bundle1) "bundle=$bundle1"
$diagJson = $null; try { $diagJson = $run1.Stdout | ConvertFrom-Json } catch { }
Assert-True "diag-json" ($null -ne $diagJson -and [bool]$diagJson.ok) "json=$($run1.Text)"
if (Test-Path -LiteralPath $bundle1) {
    $names = Get-ZipNames $bundle1
    foreach ($requiredEntry in @("summary.json", "lan.json", "license.json", "backups.json", "services.json", "ports.json",
            "scan.json", "exclusions.json", "manifest.json", "SHA256SUMS", "logs/data/app.log", "logs/data/nested/worker.log")) {
        Assert-True "diag-entry-$requiredEntry" ($names -contains $requiredEntry) "entries=$($names -join ',')"
    }
    foreach ($forbidden in @("config/offline.env", "config/mysql-root.txt", "config/admin-initial-password.txt",
            "license/clock.key", "backups/backup.key")) {
        Assert-True "diag-no-$forbidden" (-not ($names -contains $forbidden)) "forbidden entry present: $forbidden"
    }

    $lanText = Get-ZipText $bundle1 "lan.json"
    $lan = $null; try { $lan = $lanText | ConvertFrom-Json } catch { }
    Assert-True "diag-lan-json" ($null -ne $lan -and [string]$lan.configuredIp -eq "192.168.50.20") "lan=$lanText"
    Assert-True "diag-lan-urls" ($null -ne $lan -and $null -ne $lan.urls -and
        [string]$lan.urls.boss -like "*192.168.50.20:8081/boss/" -and
        [string]$lan.urls.kds -like "*192.168.50.20:8081/kds/" -and
        [string]$lan.urls.waiter -like "*192.168.50.20:8081/waiter/") "urls=$($lan.urls | ConvertTo-Json -Compress)"
    Assert-True "diag-lan-ip-change-flag" ($null -ne $lan -and $null -ne $lan.PSObject.Properties["ipChanged"]) "ipChanged missing"

    $logText = Get-ZipText $bundle1 "logs/data/app.log"
    Assert-True "diag-log-present" ($null -ne $logText) "app.log missing"
    Assert-True "diag-log-password-redacted" ($logText -notmatch "SuperSecretValue") "password leaked"
    Assert-True "diag-log-dbpass-redacted" ($logText -notmatch "DIAG-DB-PASS-SENTINEL") "db password leaked"
    Assert-True "diag-log-bearer-redacted" ($logText -notmatch "abcdefghijklmnop") "bearer leaked"
    Assert-True "diag-log-json-token-redacted" ($logText -notmatch "json-secret-value") "json token leaked"
    Assert-True "diag-log-redaction-marker" ($logText -match "\[REDACTED\]") "no redaction marker"
    $utf16Text = Get-ZipText $bundle1 "logs/data/utf16.log"
    Assert-True "diag-log-utf16-entry" ($null -ne $utf16Text -and $names -contains "logs/data/utf16.log") "utf16 log missing"
    Assert-True "diag-log-utf16-redacted" ($null -ne $utf16Text -and $utf16Text -notmatch "utf16-secret-value" -and
        $utf16Text -match "\[REDACTED\]") "utf16 token leaked or not redacted"

    $summary = Get-ZipText $bundle1 "summary.json" | ConvertFrom-Json
    Assert-True "diag-summary-installation" ([string]$summary.installation.installationId -eq $installationId) "installationId=$($summary.installation.installationId)"
    Assert-True "diag-summary-presence" ([bool]$summary.configPresence.offlineEnv -and [bool]$summary.configPresence.clockKey -and
        [bool]$summary.configPresence.backupKey -and [bool]$summary.configPresence.recoveryRecipient) "presence=$($summary.configPresence | ConvertTo-Json -Compress)"
    Assert-True "diag-summary-no-env-values" (($summary | ConvertTo-Json -Depth 12) -notmatch "DIAG-DB-PASS-SENTINEL") "env value in summary"

    $license = Get-ZipText $bundle1 "license.json" | ConvertFrom-Json
    Assert-True "diag-license-unavailable" (-not [bool]$license.available) "license unexpectedly available"
    $backups = Get-ZipText $bundle1 "backups.json" | ConvertFrom-Json
    Assert-True "diag-backup-inventory" ([int]$backups.count -eq 2 -and [int]$backups.portable -eq 1 -and [int]$backups.localOnly -eq 1) "backups=$($backups | ConvertTo-Json -Compress)"
    $scan = Get-ZipText $bundle1 "scan.json" | ConvertFrom-Json
    Assert-True "diag-scan-pass" ([bool]$scan.passed -and @($scan.hits).Count -eq 0) "scan=$($scan | ConvertTo-Json -Compress)"
    Assert-True "diag-result-scan" ([int]$diagJson.secretScanHits -eq 0 -and [int]$diagJson.backupContainers -eq 2 -and
        [int]$diagJson.portableContainers -eq 1 -and [int]$diagJson.localOnlyContainers -eq 1) "result=$($diagJson | ConvertTo-Json -Compress)"
    Assert-True "diag-result-redacted-logs" ([int]$diagJson.redactedLogs.files -ge 3 -and [int]$diagJson.redactedLogs.redactions -ge 5) "logs=$($diagJson.redactedLogs | ConvertTo-Json -Compress)"

    # Every SHA256SUMS line must match and cover every non-SHA entry.
    $sums = Get-ZipText $bundle1 "SHA256SUMS"
    $sumOk = $true
    $covered = @{}
    foreach ($line in ($sums -split "`r?`n")) {
        if ($line.Trim() -eq "") { continue }
        if ($line -notmatch '^([a-f0-9]{64})  (.+)$') { $sumOk = $false; break }
        $expected = $Matches[1]; $name = $Matches[2]
        $covered[$name] = $true
        if (-not ($names -contains $name)) { $sumOk = $false; break }
        $actual = Hash-ZipEntry $bundle1 $name
        if ($actual -ne $expected) { $sumOk = $false; break }
    }
    foreach ($name in $names) {
        if ($name -ne "SHA256SUMS" -and -not $covered.ContainsKey($name)) { $sumOk = $false; break }
    }
    Assert-True "diag-sha256sums" $sumOk "SHA256SUMS mismatch"

    # No sentinel may appear in any text entry.
    $leak = $false
    foreach ($name in $names) {
        if ($name -match '\.(json|log|txt|jsonl)$') {
            $text = Get-ZipText $bundle1 $name
            if ($text -and ($text.Contains("DIAG-DB-PASS-SENTINEL") -or $text.Contains("SuperSecretValue") -or
                $text.Contains("DIAG-ROOT-SECRET") -or $text.Contains("DIAG-ADMIN-SECRET") -or
                $text.Contains("DIAG-BACKUP-KEY-SENTINEL") -or $text.Contains("DIAG-CLOCK-KEY-SENTINEL") -or
                $text.Contains("utf16-secret-value"))) { $leak = $true; break }
        }
    }
    Assert-True "diag-no-sentinel-anywhere" (-not $leak) "sentinel found in bundle"
}

# An existing bundle is protected unless --force is explicit.
$noForce = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$bundle1`"", "--json")
Assert-True "diag-existing-bundle-rejected" ($noForce.ExitCode -eq 2 -and $noForce.Text -match "already exists") "exit=$($noForce.ExitCode) out=$($noForce.Text)"
$forceRun = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$bundle1`"", "--force", "--json")
Assert-True "diag-force-replaces-bundle" ($forceRun.ExitCode -eq 0 -and (Test-Path -LiteralPath $bundle1)) "exit=$($forceRun.ExitCode) out=$($forceRun.Text)"

# --no-logs omits the log tree.
$bundleNoLogs = Join-Path $DiagDir "nologs.zip"
$runNoLogs = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$bundleNoLogs`"", "--no-logs", "--json")
Assert-True "diag-nologs-exit" ($runNoLogs.ExitCode -eq 0) "exit=$($runNoLogs.ExitCode) out=$($runNoLogs.Text)"
if (Test-Path -LiteralPath $bundleNoLogs) {
    $namesNoLogs = Get-ZipNames $bundleNoLogs
    Assert-True "diag-nologs-entries" (-not ($namesNoLogs -contains "logs/data/app.log")) "log included with --no-logs"
}

# Kill after collect: staging remains; next run cleans it and succeeds.
$env:LSF_DIAG_TEST = "1"
try {
    $killCollect = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$(Join-Path $DiagDir 'kill-collect.zip')`"",
        "--test-mode", "--test-kill-after=collect", "--json")
} finally { Remove-Item Env:LSF_DIAG_TEST -ErrorAction SilentlyContinue }
Assert-True "diag-kill-collect-exit" ($killCollect.ExitCode -eq 137) "exit=$($killCollect.ExitCode) out=$($killCollect.Text)"
Assert-True "diag-kill-collect-left-stage" (@(Get-ChildItem -LiteralPath $DiagDir -Force -Filter ".diag-*" -ErrorAction SilentlyContinue).Count -gt 0) "no staging left after kill"
$cleanupRun = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$(Join-Path $DiagDir 'cleanup.zip')`"", "--json")
Assert-True "diag-kill-collect-cleanup" ($cleanupRun.ExitCode -eq 0) "exit=$($cleanupRun.ExitCode) out=$($cleanupRun.Text)"
Assert-True "diag-kill-collect-no-stage" (@(Get-ChildItem -LiteralPath $DiagDir -Force -Filter ".diag-*" -ErrorAction SilentlyContinue).Count -eq 0) "stage remains"

# Kill after zip: temp zip remains; next run cleans it.
$env:LSF_DIAG_TEST = "1"
try {
    $killZip = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$(Join-Path $DiagDir 'kill-zip.zip')`"",
        "--test-mode", "--test-kill-after=zip", "--json")
} finally { Remove-Item Env:LSF_DIAG_TEST -ErrorAction SilentlyContinue }
Assert-True "diag-kill-zip-exit" ($killZip.ExitCode -eq 137) "exit=$($killZip.ExitCode) out=$($killZip.Text)"
Assert-True "diag-kill-zip-left-temp" (@(Get-ChildItem -LiteralPath $DiagDir -Force -Filter "*.zip.tmp-*" -ErrorAction SilentlyContinue).Count -gt 0) "no temp zip after kill"
$cleanupZip = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$(Join-Path $DiagDir 'cleanup-zip.zip')`"", "--json")
Assert-True "diag-kill-zip-cleanup" ($cleanupZip.ExitCode -eq 0) "exit=$($cleanupZip.ExitCode) out=$($cleanupZip.Text)"
Assert-True "diag-kill-zip-no-temp" (@(Get-ChildItem -LiteralPath $DiagDir -Force -Filter "*.zip.tmp-*" -ErrorAction SilentlyContinue).Count -eq 0) "temp zip remains"

# Injected forbidden file must abort the bundle.
$env:LSF_DIAG_TEST = "1"
try {
    $leakRun = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$(Join-Path $DiagDir 'leak.zip')`"",
        "--test-mode", "--test-inject-leak", "--json")
} finally { Remove-Item Env:LSF_DIAG_TEST -ErrorAction SilentlyContinue }
Assert-True "diag-injected-leak-exit" ($leakRun.ExitCode -eq 2 -and $leakRun.Text -match "forbidden content") "exit=$($leakRun.ExitCode) out=$($leakRun.Text)"
Assert-True "diag-injected-leak-no-bundle" (-not (Test-Path -LiteralPath (Join-Path $DiagDir "leak.zip"))) "leak bundle was published"
Assert-True "diag-injected-leak-no-stage" (@(Get-ChildItem -LiteralPath $DiagDir -Force -Filter ".diag-*" -ErrorAction SilentlyContinue).Count -eq 0) "leak stage remains"

# Concurrent backup/restore lock is rejected.
$lockOut = Join-Path $OutDir "lock-holder.out.txt"
$lockErr = Join-Path $OutDir "lock-holder.err.txt"
$holder = Start-Process -FilePath $PhpExe -ArgumentList @(
    "-c", $PhpIni, $LockHelper, (Join-Path $BackupsDir "maintenance.lock"), "8"
) -PassThru -WindowStyle Hidden -RedirectStandardOutput $lockOut -RedirectStandardError $lockErr
try {
    $locked = $false
    for ($i = 0; $i -lt 40; $i++) {
        Start-Sleep -Milliseconds 100
        if ((Get-Content -LiteralPath $lockOut -Raw -ErrorAction SilentlyContinue) -match "LOCKED") { $locked = $true; break }
    }
    Assert-True "diag-lock-holder-acquired" $locked "holder did not lock"
    $concurrent = Invoke-PhpScript $DiagScript @("--install-root=`"$Stage`"", "--data-root=`"$Root`"", "--out=`"$(Join-Path $DiagDir 'concurrent.zip')`"", "--json")
    Assert-True "diag-concurrent-rejected" ($concurrent.ExitCode -eq 2 -and $concurrent.Text -match "already running") "exit=$($concurrent.ExitCode) out=$($concurrent.Text)"
} finally {
    if ($holder -and -not $holder.HasExited) { Stop-Process -Id $holder.Id -Force -ErrorAction SilentlyContinue }
}

# Cleanup: no plaintext secrets/bundles remain in the test tree.
Remove-TestTree $Root
Remove-TestTree $OutDir
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$reportSummary = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    installationId = $installationId
    checks = $results.Count
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "diagnostics-results.json") ((ConvertTo-Json -InputObject $reportSummary -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("OFF-06_DIAGNOSTICS_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-06_DIAGNOSTICS_PASS $OutDir ($($results.Count) checks)"
exit 0
