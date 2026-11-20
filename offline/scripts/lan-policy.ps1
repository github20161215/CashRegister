<#
.SYNOPSIS
Shared LAN health policy for the offline installer and its regression test.

A Windows machine whose network is classified as Public must still serve phones
on the same shop LAN. The firewall rule therefore covers the Public profile but
is always scoped to RemoteAddress=LocalSubnet. If an older rule only covers
Domain/Private, installation must fail (not report success just because the
same host can reach its own LAN IP).
#>

function Get-LanNetworkPolicy {
    param(
        [string[]]$NetworkProfiles = @(),
        $Firewall = $null,
        [int]$LanHttpStatus = 0,
        [string]$LanUrl = ""
    )

    $profiles = @($NetworkProfiles | Where-Object { $_ -ne "" } | ForEach-Object { [string]$_ })
    $publicOnly = ($profiles.Count -gt 0 -and
        (@($profiles | Where-Object { $_ -ne "Public" }).Count -eq 0))
    $result = [ordered]@{
        publicOnly = $publicOnly
        warnings = @()
        reasons = @()
    }
    if (-not $publicOnly) { return $result }

    $result.warnings += "current network profile is Public; the TCP 8081 rule still applies to LocalSubnet, so shop-LAN devices are allowed while internet exposure stays blocked"
    $fwProfiles = @()
    $fwOk = $false
    if ($null -ne $Firewall) {
        try { $fwOk = [bool]$Firewall.ok } catch { $fwOk = $false }
        try { $fwProfiles = @($Firewall.rule.profiles) } catch { $fwProfiles = @() }
    }
    if ($fwOk -and ($fwProfiles -notcontains "Public")) {
        $result.reasons += "current network profile is Public but the TCP 8081 firewall rule does not cover the Public profile; other devices would be blocked"
    }
    if ($LanUrl -ne "" -and $LanHttpStatus -ne 200) {
        $result.reasons += "current network profile is Public and the LAN URL is not reachable; verify the firewall rule includes the Public profile with LocalSubnet"
    }
    return $result
}
