param(
    [string]$StageRoot = "",
    [int]$Port = 3317
)

$ErrorActionPreference = "Stop"
$OfflineRoot = Split-Path -Parent $PSScriptRoot
$RepoRoot = Split-Path -Parent $OfflineRoot
if ($StageRoot -eq "") { $StageRoot = Join-Path $OfflineRoot "staging" }
$EvidenceRoot = Join-Path $RepoRoot "work/offline-off-01-2026-10-31"
$DataDir = Join-Path $EvidenceRoot "mysql-data"
$BaseDir = Join-Path $StageRoot "server/mysql"
$Bin = Join-Path $BaseDir "bin"
$mysqld = Join-Path $Bin "mysqld.exe"
$mysql = Join-Path $Bin "mysql.exe"
$mysqladmin = Join-Path $Bin "mysqladmin.exe"
New-Item -ItemType Directory -Force -Path $EvidenceRoot | Out-Null

if (-not (Test-Path $mysqld)) { throw "Missing staged mysqld: $mysqld" }
if (Test-Path $DataDir) { Remove-Item -Recurse -Force $DataDir }
New-Item -ItemType Directory -Force -Path $DataDir | Out-Null

$base = $BaseDir.Replace("\", "/")
$data = $DataDir.Replace("\", "/")
& $mysqld --initialize-insecure "--basedir=$base" "--datadir=$data" 2>&1 | Out-Null
if ($LASTEXITCODE -ne 0) { throw "mysqld --initialize-insecure failed" }

$proc = Start-Process -FilePath $mysqld -ArgumentList @(
    "--basedir=$base", "--datadir=$data", "--port=$Port", "--bind-address=127.0.0.1",
    "--mysqlx=0", "--skip-log-bin", "--console"
) -PassThru -WindowStyle Hidden
try {
    $ready = $false
    for ($i = 0; $i -lt 60; $i++) {
        Start-Sleep -Milliseconds 500
        $oldEap = $ErrorActionPreference; $ErrorActionPreference = "SilentlyContinue"
        & $mysqladmin "--host=127.0.0.1" "--port=$Port" -uroot ping 2>$null | Out-Null
        $pingExit = $LASTEXITCODE; $ErrorActionPreference = $oldEap
        if ($pingExit -eq 0) { $ready = $true; break }
    }
    if (-not $ready) { throw "staged MySQL did not become ready on port $Port" }

    & $mysql "--host=127.0.0.1" "--port=$Port" -uroot -e "CREATE DATABASE lishoufu_off01 CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;"
    function Import-SqlFile([string]$path) {
        $sqlArgs = @("--host=127.0.0.1", "--port=$Port", "-uroot", "--default-character-set=utf8mb4", "lishoufu_off01")
        $sqlProc = Start-Process -FilePath $mysql -ArgumentList $sqlArgs -RedirectStandardInput $path -NoNewWindow -Wait -PassThru
        if ($sqlProc.ExitCode -ne 0) { throw "SQL import failed: $path" }
    }
    Import-SqlFile (Join-Path $RepoRoot "db/schema.sql")
    foreach ($migration in @("db/migrations/20261031_01_order_reversal.sql", "db/migrations/20261031_02_front_printer_binding.sql")) {
        Import-SqlFile (Join-Path $RepoRoot $migration)
    }
    $query = "SELECT VERSION() AS version, @@collation_server AS collation, " +
        "(SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='lishoufu_off01') AS tables_count; " +
        "SELECT COUNT(*) AS refunded_qty_column FROM information_schema.columns " +
        "WHERE table_schema='lishoufu_off01' AND table_name='tbl_order_items' AND column_name='refunded_qty'; " +
        "SELECT COUNT(*) AS fund_mode_column FROM information_schema.columns " +
        "WHERE table_schema='lishoufu_off01' AND table_name='tbl_order_refunds' AND column_name='fund_mode';"
    $rows = (& $mysql "--host=127.0.0.1" "--port=$Port" -uroot --batch --raw -e $query | Out-String)
    [System.IO.File]::WriteAllText((Join-Path $EvidenceRoot "mysql-runtime.txt"), $rows,
        (New-Object System.Text.UTF8Encoding($false)))
    $version = (& $mysqld --version 2>&1 | Out-String).Trim()
    Write-Host "OFF-01_MYSQL_PASS $version port=$Port"
} finally {
    $oldEap = $ErrorActionPreference; $ErrorActionPreference = "SilentlyContinue"
    & $mysqladmin "--host=127.0.0.1" "--port=$Port" -uroot shutdown 2>$null | Out-Null
    $ErrorActionPreference = $oldEap
    if ($proc -and -not $proc.HasExited) { $proc.WaitForExit(15000) | Out-Null }
}
