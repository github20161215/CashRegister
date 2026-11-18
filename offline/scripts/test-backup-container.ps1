<#
.SYNOPSIS
OFF-06 backup container self-test.

Creates a disposable database and ProgramData-like tree, runs
backup-instance.php, verifies the encrypted container with the recovery
passphrase and the local DPAPI key, checks exclusions/plaintext, rejects a
wrong passphrase and a tampered body, and confirms missing installation.json
fails before creating a container.
#>
param(
    [string]$OutDir = "",
    [string]$PhpExe = "",
    [string]$PhpIni = "",
    [string]$MysqlExe = "",
    [string]$MysqldumpExe = "",
    [string]$Stage = "",
    [string]$Fixture = "",
    [switch]$KeepData
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-off-06-2026-11-01/backup-container" }
if ($Stage -eq "") { $Stage = Join-Path $RepoRoot "offline/staging" }
if ($PhpExe -eq "") { $PhpExe = Join-Path $Stage "server/php/php.exe" }
if ($PhpIni -eq "") { $PhpIni = Join-Path $Stage "server/php/php.ini" }
if ($MysqlExe -eq "") { $MysqlExe = Join-Path $Stage "server/mysql/bin/mysql.exe" }
if ($MysqldumpExe -eq "") { $MysqldumpExe = Join-Path $Stage "server/mysql/bin/mysqldump.exe" }
if ($Fixture -eq "") { $Fixture = Join-Path $RepoRoot "tools/offline-license-fixture.php" }
$Schema = Join-Path $RepoRoot "offline/install-resources/db/schema.sql"
$MigrationsManifest = Join-Path $RepoRoot "offline/migrations-manifest.json"
$BackupScript = Join-Path $RepoRoot "offline/scripts/backup-instance.php"
$DiagScript = Join-Path $RepoRoot "offline/scripts/diagnose-instance.php"
$ScheduledScript = Join-Path $RepoRoot "offline/scripts/backup-scheduled.ps1"
$NowScript = Join-Path $RepoRoot "offline/scripts/backup-now.ps1"
$DataRoot = Join-Path $OutDir "programdata"
$ConfigDir = Join-Path $DataRoot "config"
$DataDir = Join-Path $DataRoot "data"
$LicenseDir = Join-Path $DataRoot "license"
$BackupsDir = Join-Path $DataRoot "backups"
$Container = Join-Path $BackupsDir "off06.lsfbak"
$PassFile = Join-Path $OutDir "passphrase.txt"
$WrongPassFile = Join-Path $OutDir "wrong-passphrase.txt"
$ExtractDir = Join-Path $OutDir "extracted"
$KeysDir = Join-Path $OutDir "keys"
$DbName = "cashreg_off06_" + ([guid]::NewGuid().ToString("N").Substring(0, 8))
$DbUser = "wsluser"
$DbPass = "wsluser"
$Dsn = "mysql:host=127.0.0.1;port=3306;dbname=$DbName;charset=utf8mb4"
$MysqlCnf = Join-Path $OutDir "mysql-client.cnf"
$ShopCode = "SH-OFF06"
$InstallationId = "LSF-OFF06-" + ([guid]::NewGuid().ToString("N").Substring(0, 8).ToUpperInvariant())

$failures = New-Object System.Collections.Generic.List[string]
$results = New-Object System.Collections.Generic.List[object]

function Assert-True([string]$Name, [bool]$Condition, [string]$Detail = "") {
    $results.Add([pscustomobject]@{ name = $Name; pass = $Condition; detail = $Detail })
    if (-not $Condition) { $script:failures.Add("$Name $Detail") }
}
function Write-Utf8([string]$Path, [string]$Text) {
    [IO.File]::WriteAllText($Path, $Text, (New-Object System.Text.UTF8Encoding($false)))
}
function Hash-Text([string]$Value) {
    $sha = [System.Security.Cryptography.SHA256]::Create()
    return -join ($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($Value)) | ForEach-Object { $_.ToString("x2") })
}
function Invoke-Process([string]$Exe, [string]$ArgumentLine, [string]$StdinFile = "") {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $Exe
    $psi.Arguments = $ArgumentLine
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.RedirectStandardInput = ($StdinFile -ne "")
    $psi.CreateNoWindow = $true
    $proc = New-Object System.Diagnostics.Process
    $proc.StartInfo = $psi
    $proc.Start() | Out-Null
    if ($StdinFile -ne "") {
        try {
            $proc.StandardInput.Write([IO.File]::ReadAllText($StdinFile))
            $proc.StandardInput.Close()
        } catch {
            # The client may exit early on an SQL error; report its stderr below.
        }
    }
    $out = $proc.StandardOutput.ReadToEnd()
    $err = $proc.StandardError.ReadToEnd()
    $proc.WaitForExit()
    $code = [int]$proc.ExitCode
    $proc.Dispose()
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out; Stderr = $err; Text = ($out + $err) }
}
function Invoke-PhpScript([string]$ScriptPath, [string[]]$Arguments) {
    $line = "-c `"$PhpIni`" `"$ScriptPath`" " + ($Arguments -join " ")
    return Invoke-Process $PhpExe $line
}
function Invoke-PsScript([string]$ScriptPath, [string[]]$Arguments) {
    $line = "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$ScriptPath`" " + ($Arguments -join " ")
    return Invoke-Process "powershell.exe" $line
}
function Quote-Arg([string]$Value) {
    if ($Value -match '[\s;]') {
        return '"' + ($Value -replace '"', '\"') + '"'
    }
    return $Value
}
function Seed-SchemaMigrations([string]$Database) {
    $manifest = Get-Content -LiteralPath $MigrationsManifest -Raw | ConvertFrom-Json
    $entries = @($manifest.schema) + @($manifest.migrations)
    $lines = New-Object System.Collections.Generic.List[string]
    for ($i = 0; $i -lt $entries.Count; $i++) {
        $entry = $entries[$i]
        $path = [string]$entry.path
        $sha = [string]$entry.sha256
        $size = [int]$entry.size
        $kind = if ($i -eq 0) { "schema" } else { "migration" }
        $lines.Add("INSERT INTO schema_migrations(filename,sha256,size,kind) VALUES('$path','$sha',$size,'$kind');")
    }
    $sqlFile = Join-Path $OutDir "seed-schema-migrations.sql"
    Write-Utf8 $sqlFile (($lines -join "`n") + "`n")
    return Import-MysqlSchema $Database $sqlFile
}
function Invoke-Mysql([string[]]$Arguments) {
    $parts = @("--defaults-extra-file=$MysqlCnf") + $Arguments | ForEach-Object { Quote-Arg ([string]$_) }
    $line = $parts -join " "
    return Invoke-Process $MysqlExe $line
}
function Import-MysqlSchema([string]$Database, [string]$SqlFile) {
    # cmd.exe passes the schema file as raw UTF-8 bytes to the client; writing
    # Chinese DDL through Process.StandardInput uses the console encoding.
    $inner = "`"$MysqlExe`" --defaults-extra-file=$MysqlCnf --default-character-set=utf8mb4 $Database < `"$SqlFile`""
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = "cmd.exe"
    $psi.Arguments = "/c `"$inner`""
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
    return [pscustomobject]@{ ExitCode = $code; Stdout = $out; Stderr = $err; Text = ($out + $err) }
}
function Read-Json([string]$Path) {
    return [IO.File]::ReadAllText($Path, [Text.Encoding]::UTF8) | ConvertFrom-Json
}
function Remove-TestTree([string]$Path) {
    if (Test-Path -LiteralPath $Path) {
        Remove-Item -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue
    }
}

foreach ($required in @($PhpExe, $PhpIni, $MysqlExe, $MysqldumpExe, $Fixture, $Schema, $MigrationsManifest, $BackupScript, $DiagScript, $ScheduledScript, $NowScript)) {
    if (-not (Test-Path -LiteralPath $required)) { throw "missing required path: $required" }
}
Remove-TestTree $OutDir
New-Item -ItemType Directory -Force -Path $OutDir, $ConfigDir, $DataDir, $LicenseDir, $BackupsDir, $KeysDir, (Join-Path $DataDir "uploads/nested") | Out-Null
Write-Utf8 $MysqlCnf "[client]`nuser=$DbUser`npassword=$DbPass`nhost=127.0.0.1`nport=3306`n"
Write-Utf8 (Join-Path $DataDir "uploads/sample.txt") "off06-upload-sample"
Write-Utf8 (Join-Path $DataDir "uploads/nested/a b.txt") "off06-upload-space"
Write-Utf8 (Join-Path $ConfigDir "mysql-root.txt") "ROOT-SECRET-OFF06"
Write-Utf8 (Join-Path $ConfigDir "admin-initial-password.txt") "ADMIN-SECRET-OFF06"
Write-Utf8 $PassFile "correct horse battery staple`n"
Write-Utf8 $WrongPassFile "wrong horse battery staple`n"

$dbCreated = $false
$phpServer = $null
try {
    $r = Invoke-Mysql @("-e", "DROP DATABASE IF EXISTS ``$DbName``; CREATE DATABASE ``$DbName`` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci")
    if ($r.ExitCode -ne 0) { throw "cannot create test database: $($r.Text)" }
    $dbCreated = $true
    $r = Import-MysqlSchema $DbName $Schema
    if ($r.ExitCode -ne 0) { throw "cannot import schema: $($r.Text)" }
    $r = Seed-SchemaMigrations $DbName
    if ($r.ExitCode -ne 0) { throw "cannot seed schema_migrations: $($r.Text)" }
    $r = Invoke-PhpScript $Fixture @("seed", "--dsn=$Dsn", "--user=$DbUser", "--pass=$DbPass", "--shop=$ShopCode", "--h5-url=http://192.168.50.10:8081/")
    if ($r.ExitCode -ne 0) { throw "fixture seed failed: $($r.Text)" }
    $sourceSeed = @"
INSERT INTO tbl_shop_settings(shop_code,skey,svalue,updated_at) VALUES('$ShopCode','backup_marker','1',NOW());
INSERT INTO tbl_licenses(license_no,deployment_mode,shop_code,installation_id,customer_name,status,perpetual,software_upgrade_mode,valid_from,valid_until,grace_days,sequence,key_id,catalog_version,payload_json,payload_hash,signature,imported_at,created_at,updated_at)
VALUES('BACKUP-ACTIVE-001','offline','$ShopCode','$InstallationId','Backup Shop','active',0,'lifetime','2026-01-01 00:00:00',NULL,0,1,'test-key','1','{}',REPEAT('a',64),'sig',NOW(),NOW(),NOW());
SET @lic := LAST_INSERT_ID();
INSERT INTO tbl_license_entitlements(license_id,entitlement_code,billing_mode,quantity,valid_from,valid_until,status,source_sequence,config_json,created_at,updated_at)
VALUES(@lic,'base.lifetime','perpetual',1,'2026-01-01 00:00:00',NULL,'active',1,NULL,NOW(),NOW());
SET @ent := LAST_INSERT_ID();
INSERT INTO tbl_registered_devices(shop_code,device_type,device_code,status,first_seen_at,last_seen_at,created_at,updated_at)
VALUES('$ShopCode','pos','OFF06-DEV','active',NOW(),NOW(),NOW(),NOW());
SET @dev := LAST_INSERT_ID();
INSERT INTO tbl_license_device_assignments(license_id,entitlement_id,registered_device_id,status,activated_at,created_at,updated_at)
VALUES(@lic,@ent,@dev,'active',NOW(),NOW(),NOW());
INSERT INTO tbl_license_clock(installation_id,last_trusted_utc,max_seen_utc,anomaly_count,last_source,state_hash,updated_at)
VALUES('$InstallationId','2026-05-01 00:00:00','2026-05-01 00:00:00',0,'test','',NOW());
INSERT INTO tbl_table_qr_tokens(shop_code,table_id,status,token_hash,token_ciphertext,created_at)
VALUES('$ShopCode',(SELECT Id FROM tbl_tables WHERE shop_code='$ShopCode' LIMIT 1),'active',REPEAT('d',64),'{}',NOW());
SET @qr := LAST_INSERT_ID();
INSERT INTO tbl_h5_sessions(session_hash,qr_token_id,shop_code,table_id,order_id,order_key_hash,nonce,status,issued_at,expires_at,last_seen_at)
VALUES(REPEAT('e',64),@qr,'$ShopCode',(SELECT Id FROM tbl_tables WHERE shop_code='$ShopCode' LIMIT 1),0,'',REPEAT('f',32),'active',NOW(),DATE_ADD(NOW(),INTERVAL 1 DAY),NOW());
INSERT INTO tbl_order_keys(order_id,order_key,created_at) VALUES(999,REPEAT('g',32),NOW());
INSERT INTO tbl_print_agent_heartbeat(shop_code,machine_code,last_beat_at,created_at) VALUES('$ShopCode','OFF06MACHINE',NOW(),NOW());
INSERT INTO tbl_print_worker_heartbeat(shop_code,worker_id,last_beat_at,last_batch_no,processed_total,version) VALUES('_global_','off06-worker',NOW(),0,0,'test');
"@
    $sourceSeedFile = Join-Path $OutDir "source-seed.sql"
    Write-Utf8 $sourceSeedFile $sourceSeed
    $r = Import-MysqlSchema $DbName $sourceSeedFile
    if ($r.ExitCode -ne 0) { throw "source seed failed: $($r.Text)" }

    $components = [ordered]@{
        machineGuid = Hash-Text "OFF06-MACHINE"
        systemVolume = Hash-Text "OFF06-VOLUME"
        baseboardUuid = Hash-Text "OFF06-BOARD"
    }
    $componentsFile = Join-Path $OutDir "components.json"
    Write-Utf8 $componentsFile (($components | ConvertTo-Json -Compress) + "`n")
    $r = Invoke-PhpScript $Fixture @("keygen", "--out-dir=$KeysDir")
    if ($r.ExitCode -ne 0) { throw "keygen failed: $($r.Text)" }
    $r = Invoke-PhpScript $Fixture @("clockkey", "--path=$(Join-Path $LicenseDir 'clock.key')")
    if ($r.ExitCode -ne 0) { throw "clockkey failed: $($r.Text)" }
    $r = Invoke-PhpScript $Fixture @("clockstate", "--path=$(Join-Path $LicenseDir 'clock.state')", "--key-path=$(Join-Path $LicenseDir 'clock.key')", "--installation-id=$InstallationId")
    if ($r.ExitCode -ne 0) { throw "clockstate failed: $($r.Text)" }
    $initialPasswordFile = Join-Path $ConfigDir "admin-initial-password-real.txt"
    Write-Utf8 $initialPasswordFile "InitPass123!`n"
    $r = Invoke-PhpScript $Fixture @(
        "env", "--out=$(Join-Path $ConfigDir 'offline.env')", "--installation-id=$InstallationId",
        "--components-file=$componentsFile", "--keys-file=$(Join-Path $KeysDir 'public-keys.json')",
        "--key-file=$(Join-Path $LicenseDir 'clock.key')", "--state-file=$(Join-Path $LicenseDir 'clock.state')",
        "--data-dir=$DataDir", "--license-dir=$LicenseDir", "--db-dsn=$Dsn", "--db-user=$DbUser", "--db-pass=$DbPass",
        "--initial-password-file=$initialPasswordFile"
    )
    if ($r.ExitCode -ne 0) { throw "offline.env generation failed: $($r.Text)" }
    Remove-Item -LiteralPath $initialPasswordFile -Force
    Write-Utf8 (Join-Path $ConfigDir "server.json") ('{"url":"http://127.0.0.1:8081/","lanUrl":"http://192.168.50.10:8081/","httpPort":8081}' + "`n")
    Write-Utf8 (Join-Path $ConfigDir "installation.json") (([ordered]@{
        schemaVersion = 1; installationId = $InstallationId; shopCode = $ShopCode; productVersion = "2026.10.31.1"
        lanIp = "192.168.50.10"; lanUrl = "http://192.168.50.10:8081/"; httpPort = 8081
        hardwareFingerprint = [ordered]@{ version = 1; algorithm = "sha256"; matchMin = 2; components = $components }
    } | ConvertTo-Json -Depth 8 -Compress) + "`n")

    # 1. Create the encrypted backup.
    $backup = Invoke-PhpScript $BackupScript @(
        "--install-root=$Stage", "--data-root=$DataRoot", "--out=$Container",
        "--recovery-passphrase-file=$PassFile", "--json"
    )
    Write-Utf8 (Join-Path $OutDir "backup.out.txt") $backup.Text
    Assert-True "backup-exit" ($backup.ExitCode -eq 0) "exit=$($backup.ExitCode) out=$($backup.Text)"
    $backupJson = $null
    try { $backupJson = $backup.Stdout | ConvertFrom-Json } catch { }
    Assert-True "backup-json" ($null -ne $backupJson -and [bool]$backupJson.ok) "json=$($backup.Text)"
    Assert-True "backup-container-exists" (Test-Path -LiteralPath $Container) "container=$Container"
    Assert-True "backup-portable" ([string]$backupJson.mode -eq "portable") "mode=$($backupJson.mode)"
    Assert-True "backup-recipients" (@($backupJson.recipients).Count -eq 2 -and
        (@($backupJson.recipients | Where-Object { $_.type -eq "local-dpapi" }).Count -eq 1) -and
        (@($backupJson.recipients | Where-Object { $_.type -eq "argon2id" }).Count -eq 1)) "recipients=$($backupJson.recipients | ConvertTo-Json -Compress)"
    Assert-True "backup-backup-key-created" (Test-Path -LiteralPath (Join-Path $BackupsDir "backup.key")) "backupKeyPresent=$(Test-Path -LiteralPath (Join-Path $BackupsDir 'backup.key'))"
    Assert-True "backup-no-plaintext-stage" (@(Get-ChildItem -LiteralPath $BackupsDir -Force -Filter ".stage-*" -ErrorAction SilentlyContinue).Count -eq 0) "staging directory remains"
    Assert-True "backup-no-temp-tar" (@(Get-ChildItem -LiteralPath $BackupsDir -Force -Filter ".backup-*.tar" -ErrorAction SilentlyContinue).Count -eq 0) "temporary tar remains"
    if (-not (Test-Path -LiteralPath $Container)) { throw "backup container was not created: $($backup.Text)" }

    # 1b. Diagnostics bundle against the live test database: license summary is
    # available, schema matches the installed manifest, and the final secret
    # scan still passes with logs/config present in ProgramData.
    $diagBundle = Join-Path $OutDir "diagnostics.zip"
    $diagRun = Invoke-PhpScript $DiagScript @(
        "--install-root=`"$Stage`"", "--data-root=`"$DataRoot`"", "--out=`"$diagBundle`"", "--json"
    )
    Write-Utf8 (Join-Path $OutDir "diagnostics.out.txt") $diagRun.Text
    Assert-True "diagnostics-exit" ($diagRun.ExitCode -eq 0) "exit=$($diagRun.ExitCode) out=$($diagRun.Text)"
    $diagJson = $null; try { $diagJson = $diagRun.Stdout | ConvertFrom-Json } catch { }
    Assert-True "diagnostics-license-summary" ($null -ne $diagJson -and [bool]$diagJson.licenseAvailable -and
        [int]$diagJson.secretScanHits -eq 0) "json=$($diagRun.Text)"
    Assert-True "diagnostics-backup-inventory" ($null -ne $diagJson -and [int]$diagJson.backupContainers -ge 1) "backups=$($diagJson.backupContainers)"
    Add-Type -AssemblyName System.IO.Compression.FileSystem | Out-Null
    $diagZip = [System.IO.Compression.ZipFile]::OpenRead($diagBundle)
    try {
        $diagNames = @($diagZip.Entries | ForEach-Object { $_.FullName })
        $licenseEntry = $diagZip.GetEntry("license.json")
        $licenseReader = New-Object IO.StreamReader($licenseEntry.Open(), [Text.Encoding]::UTF8)
        try { $licenseJson = $licenseReader.ReadToEnd() | ConvertFrom-Json } finally { $licenseReader.Dispose() }
    } finally { $diagZip.Dispose() }
    Assert-True "diagnostics-no-config-secrets" (-not ($diagNames -contains "config/offline.env") -and
        -not ($diagNames -contains "license/clock.key") -and -not ($diagNames -contains "backups/backup.key")) "entries=$($diagNames -join ',')"
    Assert-True "diagnostics-schema-compatible" ([bool]$licenseJson.schemaCompatible) "license=$($licenseJson | ConvertTo-Json -Compress)"
    Remove-Item -LiteralPath $diagBundle -Force -ErrorAction SilentlyContinue

    # 1c. Real scheduled and manual entries through backup-scheduled.ps1 /
    # backup-now.ps1 (same DB/config/recipients as the container above).
    $scheduledRun = Invoke-PsScript $ScheduledScript @(
        "-InstallRoot", "`"$Stage`"", "-DataRoot", "`"$DataRoot`"", "-Trigger", "scheduled",
        "-RecoveryPassphraseFile", "`"$PassFile`"", "-NoRetention", "-Json"
    )
    Write-Utf8 (Join-Path $OutDir "backup-scheduled.out.txt") $scheduledRun.Text
    Assert-True "scheduled-backup-exit" ($scheduledRun.ExitCode -eq 0) "exit=$($scheduledRun.ExitCode) out=$($scheduledRun.Text)"
    $scheduledJson = $null; try { $scheduledJson = $scheduledRun.Stdout | ConvertFrom-Json } catch { }
    $scheduledContainer = [string]$scheduledJson.container
    Assert-True "scheduled-backup-report" ($null -ne $scheduledJson -and [bool]$scheduledJson.ok -and
        [bool]$scheduledJson.backupOk -and [string]$scheduledJson.trigger -eq "scheduled" -and
        [string]$scheduledJson.mode -eq "portable") "json=$($scheduledRun.Text)"
    Assert-True "scheduled-backup-container" ($scheduledContainer -like "*\backups\daily\Lishoufu-backup-*.lsfbak" -and
        (Test-Path -LiteralPath $scheduledContainer)) "container=$scheduledContainer"
    $reportPath = Join-Path $DataRoot "diagnostics/backup-report.json"
    Assert-True "scheduled-backup-report-file" ((Test-Path -LiteralPath $reportPath) -and
        ((Get-Content -LiteralPath $reportPath -Raw) -notmatch "correct horse battery staple")) "report missing or leaked passphrase"

    # 1d. Real retention chain: seven more actual backups (eight total) go
    # through backup-scheduled.ps1 with retention enabled. Container names must
    # match backup-retention.php's regex, the 8th run must prune the oldest
    # daily, and the current week must be promoted from the first retention run.
    $dailyDir = Join-Path $DataRoot "backups/daily"
    $weeklyDir = Join-Path $DataRoot "backups/weekly"
    $lastStamp = [IO.Path]::GetFileNameWithoutExtension($scheduledContainer).Substring("Lishoufu-backup-".Length)
    $realChainOk = $true
    $realChainDetail = @()
    $loopHashes = @()
    for ($i = 0; $i -lt 7; $i++) {
        $waited = 0
        do {
            Start-Sleep -Milliseconds 200
            $waited += 200
            $nowStamp = (Get-Date).ToString("yyyyMMdd-HHmmss")
        } while (($nowStamp -le $lastStamp) -and ($waited -lt 5000))
        $realRun = Invoke-PsScript $ScheduledScript @(
            "-InstallRoot", "`"$Stage`"", "-DataRoot", "`"$DataRoot`"", "-Trigger", "scheduled",
            "-RecoveryPassphraseFile", "`"$PassFile`"", "-Json"
        )
        if ($realRun.ExitCode -ne 0) {
            $realChainOk = $false
            $realChainDetail += "run$i exit=$($realRun.ExitCode) $($realRun.Text)"
            break
        }
        $realJson = $null
        try { $realJson = $realRun.Stdout | ConvertFrom-Json } catch { }
        if ($null -eq $realJson -or -not [bool]$realJson.ok) {
            $realChainOk = $false
            $realChainDetail += "run$i invalid report $($realRun.Text)"
            break
        }
        $loopHashes += [string]$realJson.containerSha256
        $lastStamp = [IO.Path]::GetFileNameWithoutExtension([string]$realJson.container).Substring("Lishoufu-backup-".Length)
    }
    Write-Utf8 (Join-Path $OutDir "real-retention-chain.out.txt") ($realChainDetail -join "`n")
    Assert-True "real-retention-chain-runs" $realChainOk ($realChainDetail -join "; ")
    $dailyNames = @(Get-ChildItem -LiteralPath $dailyDir -File -Filter "Lishoufu-backup-*.lsfbak" | ForEach-Object { $_.Name })
    Assert-True "real-retention-daily-7" ($dailyNames.Count -eq 7) "daily=$($dailyNames -join ',')"
    Assert-True "real-retention-oldest-pruned" (-not ($dailyNames -contains (Split-Path -Leaf $scheduledContainer))) "first container still present"
    $weeklyNames = @(Get-ChildItem -LiteralPath $weeklyDir -File -Filter "Lishoufu-backup-week-*.lsfbak" | ForEach-Object { $_.Name })
    $weeklyHash = if ($weeklyNames.Count -eq 1) { (Get-FileHash -Algorithm SHA256 (Join-Path $weeklyDir $weeklyNames[0])).Hash.ToLowerInvariant() } else { "" }
    Assert-True "real-retention-weekly-promotion" ($weeklyNames.Count -eq 1 -and $loopHashes.Count -ge 1 -and
        $weeklyHash -eq $loopHashes[0]) "weekly=$($weeklyNames -join ',') hash=$weeklyHash expected=$($loopHashes[0])"
    $latestRealReport = Get-Content -LiteralPath $reportPath -Raw | ConvertFrom-Json
    Assert-True "real-retention-latest-report" ([bool]$latestRealReport.ok -and [bool]$latestRealReport.retentionOk) "report=$($latestRealReport | ConvertTo-Json -Compress)"

    $manualRun = Invoke-PsScript $NowScript @(
        "-InstallRoot", "`"$Stage`"", "-DataRoot", "`"$DataRoot`"", "-RecoveryPassphraseFile", "`"$PassFile`"", "-Json"
    )
    Write-Utf8 (Join-Path $OutDir "backup-now.out.txt") $manualRun.Text
    Assert-True "manual-backup-now-exit" ($manualRun.ExitCode -eq 0) "exit=$($manualRun.ExitCode) out=$($manualRun.Text)"
    $manualJson = $null; try { $manualJson = $manualRun.Stdout | ConvertFrom-Json } catch { }
    $manualContainer = [string]$manualJson.container
    Assert-True "manual-backup-now-report" ($null -ne $manualJson -and [bool]$manualJson.ok -and
        [string]$manualJson.trigger -eq "manual") "json=$($manualRun.Text)"
    Assert-True "manual-backup-now-container" ($manualContainer -like "*\backups\manual\Lishoufu-manual-*.lsfbak" -and
        (Test-Path -LiteralPath $manualContainer)) "container=$manualContainer"

    # 2. Container header.
    $bytes = [IO.File]::ReadAllBytes($Container)
    $magic = [Text.Encoding]::ASCII.GetString($bytes, 0, 8)
    $headerLen = ([int]$bytes[8] -shl 24) -bor ([int]$bytes[9] -shl 16) -bor ([int]$bytes[10] -shl 8) -bor [int]$bytes[11]
    $headerText = [Text.Encoding]::UTF8.GetString($bytes, 12, $headerLen)
    $header = $headerText | ConvertFrom-Json
    Assert-True "header-magic" ($magic -eq "LSFBAK1`n") "magic=$magic"
    Assert-True "header-format" ([string]$header.format -eq "lsf-offline-backup" -and [int]$header.version -eq 1) "header=$($headerText.Substring(0, [Math]::Min(120, $headerText.Length)))"
    Assert-True "header-kdf" ([string]$header.kdf.algorithm -eq "argon2id13" -and [int]$header.kdf.memlimitKiB -eq 65536 -and
        [int]$header.kdf.opslimit -eq 3) "kdf=$($header.kdf | ConvertTo-Json -Compress)"
    Assert-True "header-payload-start" ($headerLen -gt 100 -and $bytes.Length -gt (12 + $headerLen)) "headerLen=$headerLen fileLen=$($bytes.Length)"

    # 3. Verify with the passphrase and inspect the extracted manifest.
    $verify = Invoke-PhpScript $BackupScript @(
        "--data-root=$DataRoot", "--container=$Container", "--verify",
        "--recovery-passphrase-file=$PassFile", "--extract-to=$ExtractDir", "--json"
    )
    Write-Utf8 (Join-Path $OutDir "verify-passphrase.out.txt") $verify.Text
    Assert-True "verify-passphrase-exit" ($verify.ExitCode -eq 0) "exit=$($verify.ExitCode) out=$($verify.Text)"
    $verifyJson = $null
    try { $verifyJson = $verify.Stdout | ConvertFrom-Json } catch { }
    Assert-True "verify-passphrase-ok" ($null -ne $verifyJson -and [bool]$verifyJson.verified -and
        [string]$verifyJson.recipientType -eq "argon2id") "json=$($verify.Text)"
    Assert-True "verify-sha" ([string]$verifyJson.payloadSha256 -eq [string]$header.payload.sha256) "header=$($header.payload.sha256) verify=$($verifyJson.payloadSha256)"
    Assert-True "verify-manifest" (Test-Path -LiteralPath (Join-Path $ExtractDir "manifest.json")) "manifestPresent=$(Test-Path -LiteralPath (Join-Path $ExtractDir 'manifest.json'))"
    $manifest = Read-Json (Join-Path $ExtractDir "manifest.json")
    $paths = @($manifest.files | ForEach-Object { [string]$_.path })
    Assert-True "manifest-db" ($paths -contains "db/$DbName.sql") "paths=$($paths -join ',')"
    Assert-True "manifest-config" ($paths -contains "config/offline.env" -and $paths -contains "config/server.json" -and
        $paths -contains "config/installation.json") "paths=$($paths -join ',')"
    Assert-True "manifest-clock" ($paths -contains "license/clock.state") "clockStatePresent=$($paths -contains 'license/clock.state')"
    Assert-True "manifest-uploads" ($paths -contains "uploads/sample.txt" -and $paths -contains "uploads/nested/a b.txt") "uploadPaths=$($paths -join ',')"
    Assert-True "excluded-mysql-root" ($paths -notcontains "config/mysql-root.txt" -and
        -not (Test-Path -LiteralPath (Join-Path $ExtractDir "config/mysql-root.txt"))) "mysqlRootPresent=$(Test-Path -LiteralPath (Join-Path $ExtractDir 'config/mysql-root.txt'))"
    Assert-True "excluded-admin-password" ($paths -notcontains "config/admin-initial-password.txt" -and
        -not (Test-Path -LiteralPath (Join-Path $ExtractDir "config/admin-initial-password.txt"))) "adminPasswordPresent=$(Test-Path -LiteralPath (Join-Path $ExtractDir 'config/admin-initial-password.txt'))"
    Assert-True "excluded-clock-key" ($paths -notcontains "license/clock.key" -and
        -not (Test-Path -LiteralPath (Join-Path $ExtractDir "license/clock.key"))) "clockKeyPresent=$(Test-Path -LiteralPath (Join-Path $ExtractDir 'license/clock.key'))"
    Assert-True "excluded-backup-key" ($paths -notcontains "backups/backup.key" -and
        -not (Test-Path -LiteralPath (Join-Path $ExtractDir "backups/backup.key"))) "backupKeyInContainer=$(Test-Path -LiteralPath (Join-Path $ExtractDir 'backups/backup.key'))"
    Assert-True "verify-no-temp-tar" (@(Get-ChildItem -LiteralPath $BackupsDir -Force -Filter ".verify-*" -ErrorAction SilentlyContinue).Count -eq 0) "verify temp remains"

    # 4. The encrypted container must not contain known plaintext secrets.
    $containerText = [Text.Encoding]::ASCII.GetString($bytes)
    Assert-True "no-plain-mysql-root" (-not $containerText.Contains("ROOT-SECRET-OFF06")) "rootSecretFound=$($containerText.Contains('ROOT-SECRET-OFF06'))"
    Assert-True "no-plain-admin-password" (-not $containerText.Contains("ADMIN-SECRET-OFF06")) "adminSecretFound=$($containerText.Contains('ADMIN-SECRET-OFF06'))"
    Assert-True "no-plain-passphrase" (-not $containerText.Contains("correct horse battery staple")) "passphraseFound=$($containerText.Contains('correct horse battery staple'))"
    Assert-True "no-plain-db-password" (-not $containerText.Contains("password=wsluser")) "dbPasswordFound=$($containerText.Contains('password=wsluser'))"

    # 5. Local DPAPI verification on the same machine.
    $verifyLocal = Invoke-PhpScript $BackupScript @("--data-root=$DataRoot", "--container=$Container", "--verify", "--json")
    Write-Utf8 (Join-Path $OutDir "verify-local.out.txt") $verifyLocal.Text
    Assert-True "verify-local" ($verifyLocal.ExitCode -eq 0 -and $verifyLocal.Stdout -match '"recipientType": "local-dpapi"') "exit=$($verifyLocal.ExitCode) out=$($verifyLocal.Text)"

    # 6. Wrong passphrase.
    $wrong = Invoke-PhpScript $BackupScript @(
        "--data-root=$DataRoot", "--container=$Container", "--verify", "--recovery-passphrase-file=$WrongPassFile", "--json"
    )
    Write-Utf8 (Join-Path $OutDir "verify-wrong-passphrase.out.txt") $wrong.Text
    Assert-True "wrong-passphrase-fails" ($wrong.ExitCode -eq 2 -and $wrong.Text -match "passphrase is incorrect") "exit=$($wrong.ExitCode) out=$($wrong.Text)"

    # 7. Tampered body.
    $tampered = Join-Path $OutDir "tampered.lsfbak"
    [IO.File]::WriteAllBytes($tampered, $bytes)
    $tamperedBytes = [IO.File]::ReadAllBytes($tampered)
    $tamperedBytes[$tamperedBytes.Length - 1] = $tamperedBytes[$tamperedBytes.Length - 1] -bxor 0x5a
    [IO.File]::WriteAllBytes($tampered, $tamperedBytes)
    $tamper = Invoke-PhpScript $BackupScript @(
        "--data-root=$DataRoot", "--container=$tampered", "--verify", "--recovery-passphrase-file=$PassFile", "--json"
    )
    Write-Utf8 (Join-Path $OutDir "verify-tampered.out.txt") $tamper.Text
    Assert-True "tampered-fails" ($tamper.ExitCode -eq 2 -and $tamper.Text -match "authentication failed") "exit=$($tamper.ExitCode) out=$($tamper.Text)"

    # 8. Missing installation.json must fail before creating a container.
    $missingContainer = Join-Path $BackupsDir "missing-installation.lsfbak"
    $installationPath = Join-Path $ConfigDir "installation.json"
    $installationBytes = [IO.File]::ReadAllBytes($installationPath)
    Remove-Item -LiteralPath $installationPath -Force
    try {
        $missing = Invoke-PhpScript $BackupScript @(
            "--install-root=$Stage", "--data-root=$DataRoot", "--out=$missingContainer",
            "--recovery-passphrase-file=$PassFile", "--json"
        )
    } finally {
        [IO.File]::WriteAllBytes($installationPath, $installationBytes)
    }
    Write-Utf8 (Join-Path $OutDir "missing-installation.out.txt") $missing.Text
    Assert-True "missing-installation-fails" ($missing.ExitCode -eq 2 -and $missing.Text -match "installation.json") "exit=$($missing.ExitCode) out=$($missing.Text)"
    Assert-True "missing-installation-no-container" (-not (Test-Path -LiteralPath $missingContainer)) "containerPresent=$(Test-Path -LiteralPath $missingContainer)"

    # 9. Local-only container: local key works, off-machine (key removed) does not.
    $localOnly = Join-Path $BackupsDir "local-only.lsfbak"
    $localBackup = Invoke-PhpScript $BackupScript @(
        "--install-root=$Stage", "--data-root=$DataRoot", "--out=$localOnly", "--json"
    )
    Assert-True "local-only-backup" ($localBackup.ExitCode -eq 0 -and $localBackup.Stdout -match '"mode": "local-only"') "exit=$($localBackup.ExitCode) out=$($localBackup.Text)"
    $localVerify = Invoke-PhpScript $BackupScript @("--data-root=$DataRoot", "--container=$localOnly", "--verify", "--json")
    Assert-True "local-only-verify" ($localVerify.ExitCode -eq 0 -and $localVerify.Stdout -match '"recipientType": "local-dpapi"') "exit=$($localVerify.ExitCode) out=$($localVerify.Text)"
    $backupKeyPath = Join-Path $BackupsDir "backup.key"
    Move-Item -LiteralPath $backupKeyPath -Destination "$backupKeyPath.saved" -Force
    try {
        $localOff = Invoke-PhpScript $BackupScript @("--data-root=$DataRoot", "--container=$localOnly", "--verify", "--json")
        Assert-True "local-only-offmachine-fails" ($localOff.ExitCode -eq 2 -and $localOff.Text -match "backup.key is missing") "exit=$($localOff.ExitCode) out=$($localOff.Text)"
        $localPass = Invoke-PhpScript $BackupScript @(
            "--data-root=$DataRoot", "--container=$localOnly", "--verify", "--recovery-passphrase-file=$PassFile", "--json"
        )
        Assert-True "local-only-no-passphrase-recipient" ($localPass.ExitCode -eq 2 -and $localPass.Text -match "no passphrase recovery recipient") "exit=$($localPass.ExitCode) out=$($localPass.Text)"
    } finally {
        Move-Item -LiteralPath "$backupKeyPath.saved" -Destination $backupKeyPath -Force
    }

    # 10. Vendor recovery recipient (signed recipient document + X25519 seal).
    $VendorDir = Join-Path $OutDir "vendor"
    $VendorDir2 = Join-Path $OutDir "vendor2"
    New-Item -ItemType Directory -Force -Path $VendorDir, $VendorDir2 | Out-Null
    $r = Invoke-PhpScript $Fixture @("x25519-keygen", "--out-dir=$VendorDir")
    if ($r.ExitCode -ne 0) { throw "x25519 keygen failed: $($r.Text)" }
    $r = Invoke-PhpScript $Fixture @("x25519-keygen", "--out-dir=$VendorDir2")
    if ($r.ExitCode -ne 0) { throw "x25519 keygen 2 failed: $($r.Text)" }
    $vendorPublic = (Get-Content -LiteralPath (Join-Path $VendorDir "x25519-public.txt") -Raw).Trim()
    $vendorDoc = Join-Path $VendorDir "recovery-recipient.json"
    $r = Invoke-PhpScript $Fixture @(
        "recovery-recipient", "--private-key-file=$(Join-Path $KeysDir 'private.key')",
        "--signing-key-id=off04-test-key", "--x25519-public-key=$vendorPublic",
        "--key-id=vendor-recovery-v1", "--out=$vendorDoc"
    )
    Assert-True "vendor-recipient-signed" ($r.ExitCode -eq 0) "exit=$($r.ExitCode) out=$($r.Text)"
    $vendorContainer = Join-Path $BackupsDir "vendor-only.lsfbak"
    $vendorBackup = Invoke-PhpScript $BackupScript @(
        "--install-root=$Stage", "--data-root=$DataRoot", "--out=$vendorContainer",
        "--vendor-recipient-file=$vendorDoc", "--vendor-public-keys-file=$(Join-Path $KeysDir 'public-keys.json')", "--json"
    )
    Assert-True "vendor-backup" ($vendorBackup.ExitCode -eq 0 -and $vendorBackup.Stdout -match '"mode": "portable"') "exit=$($vendorBackup.ExitCode) out=$($vendorBackup.Text)"
    $vendorVerify = Invoke-PhpScript $BackupScript @(
        "--data-root=$DataRoot", "--container=$vendorContainer", "--verify",
        "--vendor-recovery-private-key-file=$(Join-Path $VendorDir 'x25519-private.txt')",
        "--vendor-public-keys-file=$(Join-Path $KeysDir 'public-keys.json')", "--json"
    )
    Assert-True "vendor-verify" ($vendorVerify.ExitCode -eq 0 -and $vendorVerify.Stdout -match '"recipientType": "vendor-x25519"') "exit=$($vendorVerify.ExitCode) out=$($vendorVerify.Text)"
    $vendorWrong = Invoke-PhpScript $BackupScript @(
        "--data-root=$DataRoot", "--container=$vendorContainer", "--verify",
        "--vendor-recovery-private-key-file=$(Join-Path $VendorDir2 'x25519-private.txt')",
        "--vendor-public-keys-file=$(Join-Path $KeysDir 'public-keys.json')", "--json"
    )
    Assert-True "vendor-wrong-key-fails" ($vendorWrong.ExitCode -eq 2 -and $vendorWrong.Text -match "vendor recovery key is incorrect") "exit=$($vendorWrong.ExitCode) out=$($vendorWrong.Text)"
    $tamperedDoc = Join-Path $VendorDir "recovery-recipient-tampered.json"
    $docJson = Get-Content -LiteralPath $vendorDoc -Raw | ConvertFrom-Json
    $docJson.payload.x25519PublicKey = (Get-Content -LiteralPath (Join-Path $VendorDir2 'x25519-public.txt') -Raw).Trim()
    Write-Utf8 $tamperedDoc (($docJson | ConvertTo-Json -Depth 8 -Compress) + "`n")
    $vendorTampered = Invoke-PhpScript $BackupScript @(
        "--install-root=$Stage", "--data-root=$DataRoot", "--out=$(Join-Path $BackupsDir 'vendor-tampered.lsfbak')",
        "--vendor-recipient-file=$tamperedDoc", "--vendor-public-keys-file=$(Join-Path $KeysDir 'public-keys.json')", "--json"
    )
    Assert-True "vendor-tampered-document-fails" ($vendorTampered.ExitCode -eq 2 -and $vendorTampered.Text -match "signature") "exit=$($vendorTampered.ExitCode) out=$($vendorTampered.Text)"

    # 11. backup.key delete/replace/corrupt.
    $originalKey = [IO.File]::ReadAllBytes($backupKeyPath)
    Remove-Item -LiteralPath $backupKeyPath -Force
    $missingKeyVerify = Invoke-PhpScript $BackupScript @("--data-root=$DataRoot", "--container=$Container", "--verify", "--json")
    Assert-True "backup-key-deleted-local-fails" ($missingKeyVerify.ExitCode -eq 2 -and $missingKeyVerify.Text -match "backup.key is missing") "exit=$($missingKeyVerify.ExitCode) out=$($missingKeyVerify.Text)"
    $passAfterDelete = Invoke-PhpScript $BackupScript @(
        "--data-root=$DataRoot", "--container=$Container", "--verify", "--recovery-passphrase-file=$PassFile", "--json"
    )
    Assert-True "backup-key-deleted-passphrase-works" ($passAfterDelete.ExitCode -eq 0) "exit=$($passAfterDelete.ExitCode) out=$($passAfterDelete.Text)"
    $newLocal = Join-Path $BackupsDir "new-key-local.lsfbak"
    $newBackup = Invoke-PhpScript $BackupScript @("--install-root=$Stage", "--data-root=$DataRoot", "--out=$newLocal", "--json")
    Assert-True "backup-recreates-key" ($newBackup.ExitCode -eq 0 -and (Test-Path -LiteralPath $backupKeyPath)) "exit=$($newBackup.ExitCode) out=$($newBackup.Text)"
    [IO.File]::WriteAllBytes($backupKeyPath, $originalKey)
    $replacedVerify = Invoke-PhpScript $BackupScript @("--data-root=$DataRoot", "--container=$newLocal", "--verify", "--json")
    Assert-True "backup-key-replaced-fails" ($replacedVerify.ExitCode -eq 2) "exit=$($replacedVerify.ExitCode) out=$($replacedVerify.Text)"
    Write-Utf8 $backupKeyPath "{ not a key"
    $corruptBackup = Invoke-PhpScript $BackupScript @(
        "--install-root=$Stage", "--data-root=$DataRoot", "--out=$(Join-Path $BackupsDir 'corrupt-key.lsfbak')",
        "--recovery-passphrase-file=$PassFile", "--json"
    )
    Assert-True "backup-key-corrupt-fails" ($corruptBackup.ExitCode -eq 2 -and $corruptBackup.Text -match "backup.key is invalid") "exit=$($corruptBackup.ExitCode) out=$($corruptBackup.Text)"
    $passCorrupt = Invoke-PhpScript $BackupScript @(
        "--data-root=$DataRoot", "--container=$Container", "--verify", "--recovery-passphrase-file=$PassFile", "--json"
    )
    Assert-True "backup-key-corrupt-passphrase-works" ($passCorrupt.ExitCode -eq 0) "exit=$($passCorrupt.ExitCode) out=$($passCorrupt.Text)"
    [IO.File]::WriteAllBytes($backupKeyPath, $originalKey)

    # 12. Backup kill after stage/tar: next run must remove plaintext temp trees.
    foreach ($killStage in @("stage", "tar")) {
        $killContainer = Join-Path $BackupsDir "kill-$killStage.lsfbak"
        $env:LSF_BACKUP_TEST = "1"
        try {
            $killed = Invoke-PhpScript $BackupScript @(
                "--install-root=$Stage", "--data-root=$DataRoot", "--out=$killContainer",
                "--recovery-passphrase-file=$PassFile", "--test-mode", "--test-kill-after=$killStage", "--json"
            )
        } finally {
            Remove-Item Env:LSF_BACKUP_TEST -ErrorAction SilentlyContinue
        }
        Assert-True "backup-kill-$killStage-exit" ($killed.ExitCode -eq 137) "exit=$($killed.ExitCode) out=$($killed.Text)"
        $tempPresent = @(Get-ChildItem -LiteralPath $BackupsDir -Force | Where-Object {
            $_.Name -like ".stage-*" -or $_.Name -like ".backup-*.tar"
        }).Count -gt 0
        Assert-True "backup-kill-$killStage-left-temp" $tempPresent "no temp tree after kill"
        $cleanupBackup = Invoke-PhpScript $BackupScript @(
            "--install-root=$Stage", "--data-root=$DataRoot", "--out=$(Join-Path $BackupsDir ('cleanup-' + $killStage + '.lsfbak'))",
            "--recovery-passphrase-file=$PassFile", "--json"
        )
        Assert-True "backup-kill-$killStage-cleanup" ($cleanupBackup.ExitCode -eq 0) "exit=$($cleanupBackup.ExitCode) out=$($cleanupBackup.Text)"
        $leak = @(Get-ChildItem -LiteralPath $BackupsDir -Force | Where-Object {
            $_.Name -like ".stage-*" -or $_.Name -like ".backup-*.tar"
        }).Count
        Assert-True "backup-kill-$killStage-no-temp" ($leak -eq 0) "tempCount=$leak"
        $plainLeaks = @(Get-ChildItem -LiteralPath $BackupsDir -File -Force | Where-Object {
            $_.Name -notlike "*.lsfbak" -and $_.Name -ne "backup.key"
        } | Select-String -Pattern "wsluser", "ROOT-SECRET-OFF06", "ADMIN-SECRET-OFF06" -SimpleMatch)
        Assert-True "backup-kill-$killStage-no-plaintext" ($plainLeaks.Count -eq 0) "plaintext files=$($plainLeaks.Count)"
    }

    # 13. Concurrent backup/restore rejected by the shared maintenance lock.
    $LockHelper = Join-Path $RepoRoot "tools/hold-maintenance-lock.php"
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
        Assert-True "lock-holder-acquired" $locked "holder did not lock"
        $concurrentBackup = Invoke-PhpScript $BackupScript @("--data-root=$DataRoot", "--container=$Container", "--verify", "--recovery-passphrase-file=$PassFile", "--json")
        Assert-True "concurrent-backup-rejected" ($concurrentBackup.ExitCode -eq 2 -and $concurrentBackup.Text -match "already running") "exit=$($concurrentBackup.ExitCode) out=$($concurrentBackup.Text)"

        # Restore's real service gate requires the restore-with-services
        # contract when the four services are installed (even when Stopped):
        # a random token plus a matching maintenance.flag. Supply the real
        # contract, then still exercise the real shared lock below.
        $maintenanceToken = [guid]::NewGuid().ToString("N")
        $flagPath = Join-Path $BackupsDir "maintenance.flag"
        $serviceStates = [ordered]@{}
        foreach ($name in @("LishoufuWeb", "LishoufuPHP", "LishoufuPrintWorker", "LishoufuSvc")) {
            $svc = Get-Service -Name $name -ErrorAction SilentlyContinue
            $serviceStates[$name] = if ($null -eq $svc) { "Missing" } else { [string]$svc.Status }
        }
        $flag = [ordered]@{
            version = 1
            token = $maintenanceToken
            startedAt = (Get-Date).ToString("o")
            wrapperPid = $PID
            installRoot = $Stage
            dataRoot = $DataRoot
            servicesBefore = $serviceStates
            originallyRunning = @()
            servicesStopped = $true
            servicesAfterStop = $serviceStates
        }
        Write-Utf8 $flagPath (($flag | ConvertTo-Json -Depth 5) + "`n")

        $concurrentRestore = Invoke-PhpScript (Join-Path $RepoRoot "offline/scripts/restore-instance.php") @(
            "--install-root=$Stage", "--data-root=$DataRoot", "--recover-only", "--json",
            "--maintenance-token=$maintenanceToken"
        )
        Assert-True "concurrent-restore-rejected" ($concurrentRestore.ExitCode -eq 2 -and $concurrentRestore.Text -match "already running") "exit=$($concurrentRestore.ExitCode) out=$($concurrentRestore.Text)"
    } finally {
        if ($holder -and -not $holder.HasExited) { Stop-Process -Id $holder.Id -Force -ErrorAction SilentlyContinue }
        Remove-Item -LiteralPath (Join-Path $BackupsDir "maintenance.flag") -Force -ErrorAction SilentlyContinue
    }
} finally {
    Remove-TestTree $ExtractDir
    if ($dbCreated) { Invoke-Mysql @("-e", "DROP DATABASE IF EXISTS ``$DbName``") | Out-Null }
    if (-not $KeepData) {
        # Do not keep the decrypted plaintext or the container+passphrase pair.
        Remove-Item -LiteralPath $Container -Force -ErrorAction SilentlyContinue
        Remove-TestTree $DataRoot
        foreach ($file in @($PassFile, $WrongPassFile, (Join-Path $OutDir "tampered.lsfbak"))) {
            Remove-Item -LiteralPath $file -Force -ErrorAction SilentlyContinue
        }
    }
}

$summary = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    database = $DbName
    installationId = $InstallationId
    containerSha256 = $backupJson.containerSha256
    payloadSha256 = $backupJson.payloadSha256
    containerSize = $backupJson.containerSize
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "backup-results.json") ((ConvertTo-Json -InputObject $summary -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("OFF-06_BACKUP_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "OFF-06_BACKUP_PASS $OutDir"
