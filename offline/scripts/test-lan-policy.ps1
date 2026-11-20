<#
.SYNOPSIS
Regression for the Public-network install policy (P1 from 2026-11-21 review).

Simulates the case where the shop PC is on a Public Windows network and the
same host can reach its own LAN URL. The installer must NOT report success when
the firewall rule only covers Domain/Private, because other devices would still
be blocked. It must pass when the rule covers Public and is LocalSubnet-scoped.

Run: powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-lan-policy.ps1
#>
param(
    [string]$OutDir = ""
)
$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
if ($OutDir -eq "") { $OutDir = Join-Path $RepoRoot "work/offline-lan-policy-2026-11-21" }
$Policy = Join-Path $PSScriptRoot "lan-policy.ps1"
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

if (-not (Test-Path -LiteralPath $Policy)) { throw "missing lan-policy.ps1" }
. $Policy

$oldRule = [pscustomobject]@{
    ok = $true
    rule = [pscustomobject]@{
        profiles = @("Domain", "Private")
        remoteAddress = "LocalSubnet"
        protocol = "TCP"
        localPort = 8081
    }
}
$newRule = [pscustomobject]@{
    ok = $true
    rule = [pscustomobject]@{
        profiles = @("Domain", "Private", "Public")
        remoteAddress = "LocalSubnet"
        protocol = "TCP"
        localPort = 8081
    }
}

# P1 regression: Public network, same-host LAN URL returns 200, but the rule is
# only Domain/Private → install must fail.
$r = Get-LanNetworkPolicy -NetworkProfiles @("Public") -Firewall $oldRule -LanHttpStatus 200 -LanUrl "http://192.168.1.142:8081/"
Assert-True "public-old-rule-is-public" ([bool]$r.publicOnly)
Assert-True "public-old-rule-fails-install" (@($r.reasons).Count -gt 0 -and
    (($r.reasons -join "`n") -match "does not cover the Public profile"))
Assert-True "public-old-rule-warning" (@($r.warnings).Count -gt 0)

# Fixed rule: Public profile + LocalSubnet → success with an informational warning.
$r = Get-LanNetworkPolicy -NetworkProfiles @("Public") -Firewall $newRule -LanHttpStatus 200 -LanUrl "http://192.168.1.142:8081/"
Assert-True "public-new-rule-passes" (@($r.reasons).Count -eq 0)
Assert-True "public-new-rule-warns-only" (@($r.warnings).Count -eq 1)
Assert-True "public-new-rule-localsubnet" ([string]$newRule.rule.remoteAddress -eq "LocalSubnet")

# Public network but LAN URL unreachable → fail with a reachability reason.
$r = Get-LanNetworkPolicy -NetworkProfiles @("Public") -Firewall $newRule -LanHttpStatus 0 -LanUrl "http://192.168.1.142:8081/"
Assert-True "public-unreachable-fails" (@($r.reasons).Count -gt 0 -and
    (($r.reasons -join "`n") -match "LAN URL is not reachable"))

# Private network is unaffected by the Public policy.
$r = Get-LanNetworkPolicy -NetworkProfiles @("Private") -Firewall $oldRule -LanHttpStatus 200 -LanUrl "http://192.168.1.10:8081/"
Assert-True "private-network-passes" (@($r.reasons).Count -eq 0 -and -not [bool]$r.publicOnly)

$summary = [pscustomobject]@{
    generatedAt = (Get-Date).ToString("o")
    failures = [string[]]$failures.ToArray()
    results = [object[]]$results.ToArray()
}
Write-Utf8 (Join-Path $OutDir "lan-policy-results.json") ((ConvertTo-Json -InputObject $summary -Depth 8) + "`n")
if ($failures.Count -gt 0) {
    Write-Host ("LAN_POLICY_TEST_FAILED: " + ($failures -join "; "))
    exit 1
}
Write-Host "LAN_POLICY_TEST_PASS $OutDir"
