<#
.SYNOPSIS
Dry-run regression for configure-firewall.ps1.

The real rule creation needs an elevated installer; this test validates the
requested scope without touching the machine's firewall:
  * TCP only, one port (8081 by default);
  * Domain/Private/Public profiles so a Public-classified shop network works;
  * RemoteAddress=LocalSubnet, so Public still does not expose the port to the internet;
  * simulated Public-only network produces the same LocalSubnet-scoped rule;
  * invalid ports fail closed.

Run: powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-firewall-rule.ps1
#>
param(
    [string]$OutDir = ""
)
$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-firewall-2026-11-20" }
$Script = Join-Path $PSScriptRoot "configure-firewall.ps1"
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
function Invoke-Fw([string[]]$Extra) {
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = "powershell.exe"
    $psi.Arguments = (@("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", ('"' + $Script + '"'), "-DryRun", "-Json") + $Extra) -join " "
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
function Parse-Fw([string]$Text) {
    $line = ($Text -split "`r?`n" | Where-Object { $_ -match '^FIREWALL_(OK|FAIL) ' } | Select-Object -Last 1)
    if (-not $line) { return $null }
    try { return ($line.Substring($line.IndexOf('{'))) | ConvertFrom-Json } catch { return $null }
}

if (Test-Path -LiteralPath $OutDir) { Remove-Item -LiteralPath $OutDir -Recurse -Force }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$default = Invoke-Fw @()
Write-Utf8 (Join-Path $OutDir "default.out.txt") $default.Output
$json = Parse-Fw $default.Output
Assert-True "fw-dryrun-exit" ($default.ExitCode -eq 0 -and $default.Output -match "FIREWALL_OK") "exit=$($default.ExitCode) out=$($default.Output)"
Assert-True "fw-default-port" ($null -ne $json -and [int]$json.rule.localPort -eq 8081) "rule=$($json.rule | ConvertTo-Json -Compress)"
Assert-True "fw-tcp-only" ($null -ne $json -and [string]$json.rule.protocol -eq "TCP") "protocol=$($json.rule.protocol)"
Assert-True "fw-localsubnet" ($null -ne $json -and [string]$json.rule.remoteAddress -eq "LocalSubnet") "remote=$($json.rule.remoteAddress)"
$profiles = @(); if ($null -ne $json) { $profiles = @($json.rule.profiles) }
Assert-True "fw-domain-private-public" ($profiles -contains "Domain" -and $profiles -contains "Private" -and $profiles -contains "Public") "profiles=$($profiles -join ',')"
Assert-True "fw-localsubnet-keeps-public-safe" ([string]$json.rule.remoteAddress -eq "LocalSubnet") "remote=$($json.rule.remoteAddress)"

# Simulated Public-only network: same LocalSubnet-scoped rule must still work.
$public = Invoke-Fw @("-Port", "8081", "-SimulateNetworkProfile", "Public")
Write-Utf8 (Join-Path $OutDir "public.out.txt") $public.Output
$publicJson = Parse-Fw $public.Output
$publicProfiles = @(); if ($null -ne $publicJson) { $publicProfiles = @($publicJson.rule.profiles) }
Assert-True "fw-public-dryrun-exit" ($public.ExitCode -eq 0 -and $public.Output -match "FIREWALL_OK") "exit=$($public.ExitCode) out=$($public.Output)"
Assert-True "fw-public-only-flag" ($null -ne $publicJson -and [bool]$publicJson.publicOnly) "json=$($public.Output)"
Assert-True "fw-public-profile-covered" ($publicProfiles -contains "Public") "profiles=$($publicProfiles -join ',')"
Assert-True "fw-public-still-localsubnet" ($null -ne $publicJson -and [string]$publicJson.rule.remoteAddress -eq "LocalSubnet") "remote=$($publicJson.rule.remoteAddress)"

$other = Invoke-Fw @("-Port", "18081")
$otherJson = Parse-Fw $other.Output
Assert-True "fw-custom-port" ($other.ExitCode -eq 0 -and $null -ne $otherJson -and [int]$otherJson.rule.localPort -eq 18081) "exit=$($other.ExitCode) out=$($other.Output)"

$bad = Invoke-Fw @("-Port", "-1")
Write-Utf8 (Join-Path $OutDir "invalid.out.txt") $bad.Output
$badJson = Parse-Fw $bad.Output
Assert-True "fw-invalid-port-fails" ($bad.ExitCode -ne 0 -and $bad.Output -match "FIREWALL_FAIL" -and $null -ne $badJson -and -not [bool]$badJson.ok) "exit=$($bad.ExitCode) out=$($bad.Output)"

$summary = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "firewall-results.json") ((ConvertTo-Json -InputObject $summary -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("FIREWALL_TEST_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "FIREWALL_TEST_PASS $OutDir"
