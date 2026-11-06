<#
.SYNOPSIS
Build the OFF-07 updater CLI and package tool.

This script only publishes binaries into ignored work/. It does not generate an
installer, update package, service registration, or production artifact.
#>
param(
    [string]$Configuration = "Release",
    [switch]$Test
)

$ErrorActionPreference = "Stop"
$updaterRoot = $PSScriptRoot
$repoRoot = Split-Path -Parent (Split-Path -Parent $updaterRoot)
$outRoot = Join-Path $repoRoot "work/offline-off-07-2026-11-01/updater-dist"

function Invoke-DotNet([string[]]$Arguments) {
    & dotnet @Arguments
    if ($LASTEXITCODE -ne 0) {
        throw "dotnet failed: dotnet $($Arguments -join ' ')"
    }
}

New-Item -ItemType Directory -Force -Path $outRoot | Out-Null

$cliProject = Join-Path $updaterRoot "src/LishoufuUpdater.Cli/LishoufuUpdater.Cli.csproj"
$toolProject = Join-Path $updaterRoot "src/LishoufuUpdater.PackageTool/LishoufuUpdater.PackageTool.csproj"
$testProject = Join-Path $updaterRoot "tests/LishoufuUpdater.Tests/LishoufuUpdater.Tests.csproj"
$recoveryProject = Join-Path $updaterRoot "src/LishoufuUpgradeRecovery/LishoufuUpgradeRecovery.csproj"

Invoke-DotNet @("publish", $cliProject,
    "-c", $Configuration, "-r", "win-x64", "--self-contained", "true",
    "-p:PublishSingleFile=true", "-p:PublishTrimmed=false",
    "-p:DebugType=None", "-o", (Join-Path $outRoot "updater"))

Invoke-DotNet @("publish", $toolProject,
    "-c", $Configuration, "-r", "win-x64", "--self-contained", "true",
    "-p:PublishSingleFile=true", "-p:PublishTrimmed=false",
    "-p:DebugType=None", "-o", (Join-Path $outRoot "package-tool"))

Invoke-DotNet @("publish", $recoveryProject,
    "-c", $Configuration, "-r", "win-x64", "--self-contained", "true",
    "-p:PublishSingleFile=true", "-p:PublishTrimmed=false",
    "-p:DebugType=None", "-o", (Join-Path $outRoot "recovery"))

if ($Test) {
    Invoke-DotNet @("test", $testProject, "-c", $Configuration)
}

Write-Output "UPDATER_BUILD_OK $outRoot"
