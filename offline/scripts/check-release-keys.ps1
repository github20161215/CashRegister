# Release gate: refuse a production offline package that trusts test-only keys.
#
# Usage:
#   powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/check-release-keys.ps1
#   powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/check-release-keys.ps1 -AllowTestKey
#
# Exit codes: 0 = release key set is acceptable, 2 = missing/invalid/test-only key set.
# -AllowTestKey exists only for local staging and test builds; never use it for a
# package that leaves the test bench.

param(
    [string]$KeysFile = "",
    [switch]$AllowTestKey
)

$ErrorActionPreference = "Stop"

function Fail([string]$message) {
    Write-Host "RELEASE_KEY_CHECK FAIL: $message"
    exit 2
}

if ($KeysFile -eq "") {
    $repoRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
    $KeysFile = Join-Path $repoRoot "offline/license/public-keys.json"
}

if (-not (Test-Path -LiteralPath $KeysFile)) {
    Fail "missing key file: $KeysFile"
}

try {
    $keys = Get-Content -LiteralPath $KeysFile -Raw | ConvertFrom-Json
} catch {
    Fail "cannot parse JSON in $KeysFile : $($_.Exception.Message)"
}

$ids = @($keys.PSObject.Properties.Name)
if ($ids.Count -eq 0) {
    Fail "no license public keys in $KeysFile"
}

foreach ($id in $ids) {
    $value = [string]$keys.$id
    try {
        $raw = [Convert]::FromBase64String($value)
    } catch {
        Fail "key '$id' is not valid base64"
    }
    if ($raw.Length -ne 32) {
        Fail "key '$id' must decode to 32 bytes (got $($raw.Length))"
    }
}

$testIds = @($ids | Where-Object {
    $_ -eq 'off04-test-key' -or $_ -match '(?i)(^|[-_])test([-_]|$)'
})
if ($testIds.Count -gt 0) {
    if ($AllowTestKey) {
        Write-Host "RELEASE_KEY_CHECK TEST_ONLY: $($testIds -join ', ') (explicitly allowed for local/test build)"
        exit 0
    }
    Fail "test-only key id(s) present: $($testIds -join ', '). Replace with the vendor production key set."
}

Write-Host "RELEASE_KEY_CHECK OK: $($ids.Count) production key(s) in $KeysFile"
exit 0
